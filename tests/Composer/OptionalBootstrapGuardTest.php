<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Composer;

use PHPUnit\Framework\TestCase;
use SymSvel\Tooling\Composer\ComposerTransactionRunner;
use SymSvel\Tooling\Composer\OptionalBootstrapGuard;
use SymSvel\Tooling\Installation\SetupState;
use SymSvel\Tooling\Module\ModuleMigrationRegistry;
use SymSvel\Tooling\Update\ProjectChannel;

final class OptionalBootstrapGuardTest extends TestCase
{
    private string $root;
    private string $backend;
    private array $packages = [];
    private array $commands = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/symsvel-optional-bootstrap-'.bin2hex(random_bytes(6));
        $this->backend = $this->root.'/backend';
        mkdir($this->backend.'/vendor/composer', 0775, true);
        mkdir($this->backend.'/config');
        mkdir($this->backend.'/bin');
        mkdir($this->root.'/bo');
        file_put_contents($this->backend.'/bin/console', '<?php');
        $this->json($this->backend.'/config/symsvel-native-modules.json', [
            'schema' => 1,
            'modules' => ['symsvel-framework/module-roles'],
            'components' => ['app' => ['symsvel-framework/module-users']],
        ]);
        (new SetupState())->initialize($this->root);
        ProjectChannel::write($this->backend, ProjectChannel::STABLE);
        $this->publishComposer();
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    private function json(string $path, array $data): void
    {
        file_put_contents($path, json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private function publishComposer(): void
    {
        $this->json($this->backend.'/composer.json', ['require' => array_fill_keys(array_keys($this->packages), '^1.0')]);
        $this->json($this->backend.'/composer.lock', ['packages' => array_values($this->packages)]);
        $this->json($this->backend.'/vendor/composer/installed.json', ['packages' => array_values($this->packages)]);
    }

    private function addPackage(string $slug, bool $optional = false, array $requires = [], bool $official = true): void
    {
        $name = 'symsvel-framework/module-'.$slug;
        $module = $this->backend.'/vendor/'.$name;
        $class = ucfirst($slug);
        mkdir($module.'/back/src', 0775, true);
        mkdir($module.'/docs/dev', 0775, true);
        file_put_contents($module.'/back/src/'.$class.'Bundle.php', '<?php');
        $this->json($module.'/composer.json', ['name' => $name, 'autoload' => ['psr-4' => ['SymSvel\\Module\\'.$class.'\\' => 'back/src/']]]);
        $this->json($module.'/module.json', [
            'schema' => 1, 'name' => $class, 'components' => ['back' => 'back'],
            'documentation' => ['dev' => 'docs/dev'], 'dependencies' => $optional ? ['roles' => '*'] : [], 'extensions' => [], 'tables' => [],
        ]);
        $entry = [
            'name' => $name, 'version' => 'v1.0.0',
            'source' => ['type' => 'git', 'url' => $official ? 'https://github.com/Symsvel-Framework/symsvel-module-'.$slug.'.git' : 'https://example.invalid/module.git', 'reference' => str_repeat('a', 40)],
        ];
        if ($optional) {
            $entry['extra']['symsvel-module']['catalogue'] = [
                'schema' => 1, 'name' => ['en' => 'Demo', 'fr' => 'Démo'],
                'description' => ['en' => 'Test', 'fr' => 'Essai'], 'requiresAny' => $requires,
            ];
            mkdir($module.'/Migration');
            file_put_contents($module.'/Migration/Initial.php', '<?php // deferred migration source');
        }
        $this->packages[$name] = $entry;
        $this->publishComposer();
    }

    private function runner(array $requires = [], bool $official = true, bool $metadata = true): ComposerTransactionRunner
    {
        return new ComposerTransactionRunner(commandRunner: function (array $command) use ($requires, $official, $metadata): void {
            $this->commands[] = $command;
            if (($command[0] ?? null) === 'composer' && ($command[1] ?? null) === 'require') {
                $name = $command[2];
                if ($name === 'symsvel-framework/module-roles') {
                    $this->addPackage('roles');
                } elseif ($name === 'symsvel-framework/module-demo') {
                    $this->addPackage('demo', $metadata, $requires, $official);
                } else {
                    self::fail('Unexpected package');
                }
            }
        });
    }

    public function testNativeThenOptionalTransactionsDeferMigrationsUntilSetup(): void
    {
        $runner = $this->runner();
        $runner->run($this->backend, ['require', 'symsvel-framework/module-roles'], bootstrap: true);
        self::assertFileExists($this->backend.'/.symsvel/modules.json');
        self::assertSame(['roles'], array_column(json_decode(file_get_contents($this->backend.'/.symsvel/modules.json'), true)['modules'], 'module'));
        $runner->run($this->backend, ['require', 'symsvel-framework/module-demo'], optionalBootstrap: true);
        $requires = array_values(array_filter($this->commands, static fn (array $c): bool => array_slice($c, 0, 2) === ['composer', 'require']));
        self::assertSame([
            ['composer', 'require', 'symsvel-framework/module-roles', '--no-scripts'],
            ['composer', 'require', 'symsvel-framework/module-demo', '--no-scripts'],
        ], $requires);
        self::assertSame(['roles', 'demo'], array_column(json_decode(file_get_contents($this->backend.'/.symsvel/modules.json'), true)['modules'], 'module'));
        self::assertSame([], (new ModuleMigrationRegistry())->read($this->root));
        self::assertSame(SetupState::PENDING, (new SetupState())->read($this->root));
        self::assertFileDoesNotExist($this->backend.'/.env.local');
        foreach ($this->commands as $command) {
            self::assertNotContains('symsvel:module:migrations:compile', $command);
            self::assertNotContains('symsvel:settings:sync', $command);
        }
    }

    public function testOptionalCannotRunBeforeNativeOrWithNativeFlag(): void
    {
        foreach ([[['require', 'symsvel-framework/module-demo'], false, true], [['require', 'symsvel-framework/module-demo'], true, false], [['require', 'symsvel-framework/module-demo'], true, true]] as [$arguments, $native, $optional]) {
            try {
                $this->runner()->run($this->backend, $arguments, bootstrap: $native, optionalBootstrap: $optional);
                self::fail('Invalid bootstrap accepted');
            } catch (\RuntimeException) {
                self::assertSame([], $this->commands);
            }
        }
    }

    public function testOptionalRejectsNativePackagesOptionsAndConfiguredSetup(): void
    {
        $runner = $this->runner();
        $runner->run($this->backend, ['require', 'symsvel-framework/module-roles'], bootstrap: true);
        $before = $this->commands;
        foreach ([
            ['require', 'symsvel-framework/module-roles'],
            ['require', 'symsvel-framework/module-users'],
            ['require', 'symsvel-framework/module-demo:dev-dev'],
            ['require', 'vendor/unrelated'],
            ['require', 'symsvel-framework/module-demo', '--ignore-platform-reqs'],
            ['update', 'symsvel-framework/module-demo'],
            ['remove', 'symsvel-framework/module-demo'],
        ] as $arguments) {
            try {
                $runner->run($this->backend, $arguments, optionalBootstrap: true);
                self::fail('Invalid optional request accepted');
            } catch (\RuntimeException) {
                self::assertSame($before, $this->commands);
            }
        }
        file_put_contents($this->backend.'/.env.local', 'DATABASE_URL=sqlite:///test');
        try {
            $runner->run($this->backend, ['require', 'symsvel-framework/module-demo'], optionalBootstrap: true);
            self::fail('Configured setup accepted');
        } catch (\RuntimeException) {
            self::assertSame($before, $this->commands);
        }
    }

    public function testOptionalFailureRestoresCompletedNativeTransactionBeforeScripts(): void
    {
        $this->runner()->run($this->backend, ['require', 'symsvel-framework/module-roles'], bootstrap: true);
        $lock = file_get_contents($this->backend.'/composer.lock');
        $inventory = file_get_contents($this->backend.'/.symsvel/modules.json');
        $baselinePackages = $this->packages;
        foreach ([[['app'], true, true], [[], false, true], [[], true, false]] as [$requires, $official, $metadata]) {
            $this->commands = [];
            $this->packages = $baselinePackages;
            try {
                $this->runner($requires, $official, $metadata)->run($this->backend, ['require', 'symsvel-framework/module-demo'], optionalBootstrap: true);
                self::fail('Unqualified optional package accepted');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('dependencies restored', $error->getMessage());
            }
            self::assertSame([['composer', 'require', 'symsvel-framework/module-demo', '--no-scripts']], $this->commands);
            self::assertSame($lock, file_get_contents($this->backend.'/composer.lock'));
            self::assertSame($inventory, file_get_contents($this->backend.'/.symsvel/modules.json'));
            self::assertDirectoryExists($this->backend.'/vendor/symsvel-framework/module-roles');
            self::assertDirectoryDoesNotExist($this->backend.'/vendor/symsvel-framework/module-demo');
        }
    }

    public function testDictionariesHaveIdenticalKeysAndPlaceholders(): void
    {
        $en = require dirname(__DIR__, 2).'/translations/optional_bootstrap.en.php';
        $fr = require dirname(__DIR__, 2).'/translations/optional_bootstrap.fr.php';
        self::assertSame(array_keys($en), array_keys($fr));
        foreach ($en as $key => $message) {
            self::assertNotSame('', trim($message));
            self::assertNotSame('', trim($fr[$key]));
            preg_match_all('/%[a-z]+%/', $message, $left);
            preg_match_all('/%[a-z]+%/', $fr[$key], $right);
            self::assertSame($left, $right);
        }
    }
}
