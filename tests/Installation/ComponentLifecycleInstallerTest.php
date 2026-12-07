<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Installation;

use PHPUnit\Framework\TestCase;
use SymSvel\Tooling\Installation\ComponentLifecycleInstaller;
use SymSvel\Tooling\Installation\ComponentInstaller;
use SymSvel\Tooling\Composer\ComposerTransactionRunner;
use SymSvel\Tooling\Installation\SetupState;
use Symfony\Component\Process\Process;

final class ComponentLifecycleInstallerTest extends TestCase
{
    private string $workspace;

    protected function setUp(): void
    {
        $this->workspace = sys_get_temp_dir().'/symsvel-lifecycle-'.bin2hex(random_bytes(8));
        mkdir($this->workspace.'/backend', 0775, true);
        file_put_contents($this->workspace.'/backend/composer.json', '{}');
        \SymSvel\Tooling\Update\ProjectChannel::write($this->workspace.'/backend', \SymSvel\Tooling\Update\ProjectChannel::DEV);
        mkdir($this->workspace.'/backend/vendor/composer', 0775, true);
        file_put_contents($this->workspace.'/backend/vendor/composer/installed.json', '{"packages":[]}');
        mkdir($this->workspace.'/backend/config');
        file_put_contents($this->workspace.'/backend/config/symsvel-native-modules.json', json_encode([
            'schema' => 1,
            'modules' => [],
            'components' => ['app' => ['symsvel-framework/module-users']],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($this->workspace.'/backend/composer.lock', '{"packages":[]}');
        (new SetupState())->initialize($this->workspace);
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', '--', $this->workspace]))->mustRun();
    }


    public function testSnapshotCaptureFailureDiscardsCheckpointBeforeInstall(): void
    {
        $outside = $this->workspace.'/outside';
        mkdir($outside);
        file_put_contents($outside.'/keep.txt', 'untouched');
        symlink($outside, $this->workspace.'/bo');

        try {
            (new ComponentLifecycleInstaller())->install($this->workspace.'/backend', 'app');
            self::fail('A symbolic workspace component must prevent snapshot capture.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Snapshot refused', $error->getMessage());
        }

        self::assertDirectoryDoesNotExist($this->workspace.'/app');
        self::assertSame('untouched', file_get_contents($outside.'/keep.txt'));
        self::assertTrue(is_link($this->workspace.'/bo'));
        self::assertSame([], glob($this->workspace.'/backend/.symsvel/transactions/update-*') ?: []);
    }

    public function testRollsBackNewComponentAfterSvelteSyncFailure(): void
    {
        $repository = $this->workspace.'/fixture';
        mkdir($repository);
        foreach ([['git', 'init', '-b', 'dev'], ['git', 'config', 'user.email', 'ci@example.test'], ['git', 'config', 'user.name', 'CI']] as $command) {
            (new Process($command, $repository))->mustRun();
        }
        file_put_contents($repository.'/package.json', '{"name":"symsvel-fixture","version":"1.0.0","scripts":{"build":"echo build-ok"}}');
        file_put_contents($repository.'/package-lock.json', '{"name":"symsvel-fixture","version":"1.0.0","lockfileVersion":3,"requires":true,"packages":{"":{"name":"symsvel-fixture","version":"1.0.0"}}}');
        // Deliberately omit src/lib and src/routes: npm succeeds but Svelte sync must fail.
        (new Process(['git', 'add', '.'], $repository))->mustRun();
        (new Process(['git', 'commit', '-m', 'fixture'], $repository))->mustRun();
        file_put_contents($this->workspace.'/backend/marker.txt', 'untouched');

        $installer = $this->installer($repository);
        try {
            $installer->install($this->workspace.'/backend', 'app');
            self::fail('Invalid Svelte layout must fail after clone and npm.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('previous state restored', $error->getMessage());
        }
        self::assertDirectoryDoesNotExist($this->workspace.'/app');
        self::assertSame('untouched', file_get_contents($this->workspace.'/backend/marker.txt'));
    }


    public function testInstallsValidComponentSuccessfully(): void
    {
        $repository = $this->workspace.'/fixture-success';
        mkdir($repository.'/src/routes', 0775, true);
        mkdir($repository.'/src/lib', 0775, true);
        file_put_contents($repository.'/src/routes/.gitkeep', '');
        file_put_contents($repository.'/src/lib/.gitkeep', '');
        foreach ([['git', 'init', '-b', 'dev'], ['git', 'config', 'user.email', 'ci@example.test'], ['git', 'config', 'user.name', 'CI']] as $command) {
            (new Process($command, $repository))->mustRun();
        }
        file_put_contents($repository.'/package.json', '{"name":"symsvel-fixture","version":"1.0.0","scripts":{"build":"echo build-ok"}}');
        file_put_contents($repository.'/package-lock.json', '{"name":"symsvel-fixture","version":"1.0.0","lockfileVersion":3,"requires":true,"packages":{"":{"name":"symsvel-fixture","version":"1.0.0"}}}');
        (new Process(['git', 'add', '.'], $repository))->mustRun();
        (new Process(['git', 'commit', '-m', 'fixture'], $repository))->mustRun();

        ($this->installer($repository))
            ->install($this->workspace.'/backend', 'app');

        self::assertDirectoryDoesNotExist($this->workspace.'/app/.git');
        self::assertFileDoesNotExist($this->workspace.'/app/.git');
        self::assertFileExists($this->workspace.'/backend/.symsvel/components.json');
        $manifest = (new \SymSvel\Tooling\Update\ComponentManifest($this->workspace.'/backend'))->get('app');
        self::assertNotNull($manifest);
        self::assertMatchesRegularExpression('/^[a-f0-9]{40}$/D', $manifest['revision']);
        self::assertArrayHasKey('src/routes/.gitkeep', $manifest['files']);
        self::assertFileExists($this->workspace.'/backend/.symsvel/svelte-files.json');
        self::assertSame(['require', 'symsvel-framework/module-users'], json_decode((string) file_get_contents($this->workspace.'/backend/native-module-invocation.json'), true, 512, JSON_THROW_ON_ERROR));
    }


    public function testRollsBackWhenPostSyncBuildFails(): void
    {
        $repository = $this->workspace.'/fixture-build-failure';
        mkdir($repository.'/src/routes', 0775, true);
        mkdir($repository.'/src/lib', 0775, true);
        file_put_contents($repository.'/src/routes/.gitkeep', '');
        file_put_contents($repository.'/src/lib/.gitkeep', '');
        foreach ([['git', 'init', '-b', 'dev'], ['git', 'config', 'user.email', 'ci@example.test'], ['git', 'config', 'user.name', 'CI']] as $command) {
            (new Process($command, $repository))->mustRun();
        }
        // ComponentInstaller builds once; lifecycle installer rebuilds after Svelte sync.
        // The second build deliberately fails to exercise the later rollback path.
        file_put_contents($repository.'/package.json', '{"name":"symsvel-fixture","version":"1.0.0","scripts":{"build":"test ! -f build-once && touch build-once"}}');
        file_put_contents($repository.'/package-lock.json', '{"name":"symsvel-fixture","version":"1.0.0","lockfileVersion":3,"requires":true,"packages":{"":{"name":"symsvel-fixture","version":"1.0.0"}}}');
        (new Process(['git', 'add', '.'], $repository))->mustRun();
        (new Process(['git', 'commit', '-m', 'fixture'], $repository))->mustRun();
        file_put_contents($this->workspace.'/backend/marker.txt', 'before');

        try {
            ($this->installer($repository))
                ->install($this->workspace.'/backend', 'app');
            self::fail('The second build must fail.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('previous state restored', $error->getMessage());
            self::assertStringContainsString('Build after synchronization failed', $error->getMessage());
        }

        self::assertDirectoryDoesNotExist($this->workspace.'/app');
        self::assertSame('before', file_get_contents($this->workspace.'/backend/marker.txt'));
        self::assertFileDoesNotExist($this->workspace.'/backend/.symsvel/svelte-files.json');
        self::assertFileDoesNotExist($this->workspace.'/backend/vendor/native-module-fixture.php');
        self::assertFileDoesNotExist($this->workspace.'/backend/native-module-invocation.json');
        self::assertSame('{}', file_get_contents($this->workspace.'/backend/composer.json'));
        self::assertSame('{"packages":[]}', file_get_contents($this->workspace.'/backend/composer.lock'));
    }

    private function installer(string $repository): ComponentLifecycleInstaller
    {
        $runner = new ComposerTransactionRunner(commandRunner: static function (array $command, string $backend): void {
            if (($command[1] ?? null) !== 'require') {
                return;
            }
            file_put_contents($backend.'/native-module-invocation.json', json_encode(array_slice($command, 1), JSON_THROW_ON_ERROR));
            // Simulate real Composer side effects so a final build failure must
            // restore the dependency manifests and vendor, not only sources.
            file_put_contents($backend.'/composer.json', '{"require":{"symsvel-framework/module-users":"1.0"}}');
            file_put_contents($backend.'/composer.lock', '{"packages":[{"name":"symsvel-framework/module-users"}]}');
            file_put_contents($backend.'/vendor/native-module-fixture.php', 'installed');
        });
        return new ComponentLifecycleInstaller(new ComponentInstaller(['app' => $repository]), transactions: $runner);
    }

    public function testRejectsUnknownComponentWithoutTouchingWorkspace(): void
    {
        try {
            (new ComponentLifecycleInstaller())->install($this->workspace.'/backend', 'unknown');
            self::fail('An unknown component must be rejected.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('Unknown component', $error->getMessage());
        }
        self::assertSame(\SymSvel\Tooling\Update\ProjectChannel::DEV, \SymSvel\Tooling\Update\ProjectChannel::read($this->workspace.'/backend'));
        self::assertSame(['project.json'], array_values(array_diff(scandir($this->workspace.'/backend/.symsvel') ?: [], ['.', '..'])));
    }

    public function testRejectsExistingComponentWithoutTouchingItsFiles(): void
    {
        mkdir($this->workspace.'/app');
        file_put_contents($this->workspace.'/app/local.txt', 'keep me');
        try {
            (new ComponentLifecycleInstaller())->install($this->workspace.'/backend', 'app');
            self::fail('Existing component must be preserved.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('already exists', $error->getMessage());
        }
        self::assertSame('keep me', file_get_contents($this->workspace.'/app/local.txt'));
        self::assertSame(\SymSvel\Tooling\Update\ProjectChannel::DEV, \SymSvel\Tooling\Update\ProjectChannel::read($this->workspace.'/backend'));
        self::assertSame(['project.json'], array_values(array_diff(scandir($this->workspace.'/backend/.symsvel') ?: [], ['.', '..'])));
    }
}
