<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Composer;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use SymSvel\Tooling\Composer\ComposerTransactionRunner;
use SymSvel\Tooling\Update\ComponentManifest;

final class NativeWorkspaceTransactionTest extends TestCase
{
    private string $root;
    private string $backend;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/symsvel-native-workspace-'.bin2hex(random_bytes(8));
        $this->backend = $this->root.'/backend';
        mkdir($this->backend.'/vendor/composer', 0775, true);
        mkdir($this->backend.'/bin');
        file_put_contents($this->backend.'/bin/console', '<?php // fixture');
        file_put_contents($this->backend.'/composer.json', '{}');
        file_put_contents($this->backend.'/composer.lock', '{"packages":[]}');
        file_put_contents($this->backend.'/vendor/composer/installed.json', '{"packages":[]}');
        foreach (['bo', 'app', 'front'] as $scope) {
            $directory = $this->root.'/'.$scope;
            mkdir($directory.'/node_modules', 0775, true);
            mkdir($directory.'/build');
            mkdir($this->root.'/upstream-'.$scope);
            file_put_contents($directory.'/package.json', '{}');
            file_put_contents($directory.'/native.txt', 'before');
            file_put_contents($directory.'/project.txt', 'custom');
            file_put_contents($directory.'/node_modules/dependency.txt', 'original dependency');
            file_put_contents($directory.'/build/index.html', 'old build');
            file_put_contents($this->root.'/upstream-'.$scope.'/native.txt', 'after');
            (new ComponentManifest($this->backend))->set($scope, 'old-'.$scope, ['native.txt' => hash('sha256', 'before')]);
        }
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    private function prepared(): array
    {
        $result = [];
        foreach (['bo', 'app', 'front'] as $scope) {
            $changed = $scope !== 'front';
            $result[$scope] = [
                'revision' => $changed ? 'new-'.$scope : 'old-'.$scope,
                'baseline' => ['native.txt' => hash('sha256', 'before')],
                'incoming' => ['native.txt' => hash('sha256', $changed ? 'after' : 'before')],
                'plan' => ['add' => [], 'replace' => $changed ? ['native.txt'] : [], 'delete' => [], 'conflicts' => []],
                'upstream' => $this->root.'/upstream-'.$scope,
            ];
        }
        return $result;
    }

    public function testNativeAndModuleChangesBuildOnceAndUnchangedFrontIsSkipped(): void
    {
        $commands = [];
        $runner = new ComposerTransactionRunner(commandRunner: function (array $command, string $cwd, ?callable $progress, array $environment) use (&$commands): void {
            $commands[] = [basename($cwd), $command];
            if ($command === ['composer', 'run-script', 'post-update-cmd']) {
                self::assertSame('1', $environment['SYMSVEL_DEFER_BUILDS']);
                self::assertSame('after', file_get_contents($this->root.'/app/native.txt'));
                file_put_contents($this->backend.'/.symsvel/svelte-files.json', json_encode([
                    'app/src/lib/feature.ts' => hash('sha256', 'module'),
                ], JSON_THROW_ON_ERROR));
            }
            if ($command === ['npm', 'run', 'build']) {
                file_put_contents($cwd.'/build/index.html', 'new build');
            }
        });
        $runner->run($this->backend, ['update'], interfaceUpdates: $this->prepared());
        $builds = array_values(array_filter($commands, static fn (array $entry): bool => $entry[1][0] === 'npm'));
        self::assertSame([['bo', ['npm', 'run', 'build']], ['app', ['npm', 'run', 'build']]], $builds);
        self::assertSame('new-app', (new ComponentManifest($this->backend))->get('app')['revision']);
        self::assertSame('old-front', (new ComponentManifest($this->backend))->get('front')['revision']);
        self::assertSame('old build', file_get_contents($this->root.'/front/build/index.html'));
        self::assertSame('custom', file_get_contents($this->root.'/bo/project.txt'));
    }

    public function testFailureInLaterInterfaceRestoresEarlierBuildAndAllNativeProvenance(): void
    {
        $before = file_get_contents($this->backend.'/.symsvel/components.json');
        $runner = new ComposerTransactionRunner(commandRunner: function (array $command, string $cwd): void {
            if ($command[0] === 'composer' && $command[1] === 'update') {
                file_put_contents($this->backend.'/composer.lock', '{"packages":[],"mutated":true}');
                file_put_contents($this->backend.'/vendor/new.txt', 'temporary');
            }
            if ($command === ['npm', 'run', 'build']) {
                file_put_contents($cwd.'/build/index.html', 'new build');
                file_put_contents($cwd.'/node_modules/dependency.txt', 'changed');
                if (basename($cwd) === 'app') {
                    throw new \RuntimeException('Injected App build failure');
                }
            }
        });
        try {
            $runner->run($this->backend, ['update'], interfaceUpdates: $this->prepared());
            self::fail('Build failure was not propagated.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('dependencies restored', $error->getMessage());
            self::assertStringContainsString('Injected App build failure', $error->getMessage());
        }
        self::assertSame($before, file_get_contents($this->backend.'/.symsvel/components.json'));
        self::assertSame('{"packages":[]}', file_get_contents($this->backend.'/composer.lock'));
        self::assertFileDoesNotExist($this->backend.'/vendor/new.txt');
        foreach (['bo', 'app', 'front'] as $scope) {
            self::assertSame('before', file_get_contents($this->root.'/'.$scope.'/native.txt'));
            self::assertSame('old build', file_get_contents($this->root.'/'.$scope.'/build/index.html'));
            self::assertSame('original dependency', file_get_contents($this->root.'/'.$scope.'/node_modules/dependency.txt'));
            self::assertSame('custom', file_get_contents($this->root.'/'.$scope.'/project.txt'));
        }
    }
}
