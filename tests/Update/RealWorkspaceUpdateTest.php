<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Update;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use SymSvel\Tooling\Update\BackendNativeUpdater;
use SymSvel\Tooling\Update\ComponentManifest;
use SymSvel\Tooling\Update\ComponentNativeSource;
use SymSvel\Tooling\Update\ProjectChannel;

/** Real Git, Composer, npm, Node and SQLite; no external repositories or command mocks. */
final class RealWorkspaceUpdateTest extends TestCase
{
    private string $root;
    private string $backend;
    private array $repositories = [];

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Unix native update fixture; Windows has dedicated process qualification.');
        }
        foreach (['git', 'composer', 'npm', 'node', 'sqlite3'] as $executable) {
            $probe = new Process([$executable, '--version']);
            $probe->run();
            if (!$probe->isSuccessful()) {
                self::markTestSkipped($executable.' unavailable.');
            }
        }
        $this->root = sys_get_temp_dir().'/symsvel-real-update-'.bin2hex(random_bytes(8));
        $this->backend = $this->root.'/backend';
        mkdir($this->root, 0700, true);
    }

    protected function tearDown(): void
    {
        if (isset($this->root)) {
            (new Filesystem())->remove($this->root);
        }
    }

    public function testRealUpdateRestoresAfterLateBuildFailureThenSucceedsAndSkipsCurrentBuilds(): void
    {
        $this->prepareWorkspace();
        $manifestPath = $this->backend.'/.symsvel/components.json';
        $receiptPath = $this->root.'/.symsvel/migrations.json';
        $original = [
            'manifest' => file_get_contents($manifestPath),
            'composer' => file_get_contents($this->backend.'/composer.json'),
            'lock' => file_get_contents($this->backend.'/composer.lock'),
            'receipt' => file_get_contents($receiptPath),
        ];
        $this->publishUpgrade();
        file_put_contents($this->root.'/app/.fail-build', '1');
        $updater = new BackendNativeUpdater(new ComponentNativeSource($this->repositories));
        $output = '';
        $progress = static function (string $message) use (&$output): void { $output .= $message; };
        try {
            $updater->updateWorkspace($this->backend, $progress);
            self::fail('Real App build should fail after BO succeeds.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('dependencies restored', $error->getMessage(), $output);
            self::assertStringContainsString('npm run build', $error->getMessage(), $output);
        }
        self::assertStringContainsString('qualified build bo: after', $output);
        self::assertStringContainsString('injected app build failure', $output);
        self::assertSame($original['manifest'], file_get_contents($manifestPath));
        self::assertSame($original['composer'], file_get_contents($this->backend.'/composer.json'));
        self::assertSame($original['lock'], file_get_contents($this->backend.'/composer.lock'));
        self::assertSame($original['receipt'], file_get_contents($receiptPath));
        self::assertSame('before', $this->query('SELECT value FROM records'));
        self::assertSame('0', $this->query("SELECT COUNT(*) FROM sqlite_master WHERE name='added'"));
        self::assertSame('1.0.0', $this->installedVersion());
        self::assertSame('before', file_get_contents($this->backend.'/native.txt'));
        foreach (['bo', 'app', 'front'] as $scope) {
            self::assertSame('before', file_get_contents($this->root.'/'.$scope.'/native.txt'));
            self::assertSame('before|1.0.0|http://api.choralys.local', file_get_contents($this->root.'/'.$scope.'/build/index.html'));
            self::assertSame('keep '.$scope, file_get_contents($this->root.'/'.$scope.'/project.txt'));
            self::assertSame('1.0.0', $this->npmVersion($scope));
        }
        self::assertSame([], glob($this->backend.'/.symsvel/transactions/*'));

        unlink($this->root.'/app/.fail-build');
        $output = '';
        $updater->updateWorkspace($this->backend, $progress);
        self::assertSame('after', $this->query('SELECT value FROM records'));
        self::assertSame('1', $this->query("SELECT COUNT(*) FROM sqlite_master WHERE name='added'"));
        self::assertNotSame($original['receipt'], file_get_contents($receiptPath));
        self::assertSame('1.1.0', $this->installedVersion());
        self::assertSame('after', file_get_contents($this->backend.'/native.txt'));
        $manifest = new ComponentManifest($this->backend);
        foreach (['back', 'bo', 'app', 'front'] as $scope) {
            self::assertSame(trim($this->runProcess(['git', 'rev-parse', 'HEAD'], $this->repositories[$scope])), $manifest->get($scope)['revision']);
        }
        foreach (['bo', 'app'] as $scope) {
            self::assertSame('after|1.1.0|http://api.choralys.local', file_get_contents($this->root.'/'.$scope.'/build/index.html'));
            self::assertSame('1.1.0', $this->npmVersion($scope));
            self::assertSame('keep '.$scope, file_get_contents($this->root.'/'.$scope.'/project.txt'));
            self::assertSame(1, substr_count($output, 'qualified build '.$scope.': after'));
        }
        self::assertStringNotContainsString('qualified build front:', $output);
        self::assertSame('before|1.0.0|http://api.choralys.local', file_get_contents($this->root.'/front/build/index.html'));
        self::assertSame([], glob($this->backend.'/.symsvel/transactions/*'));

        // An unchanged native revision still permits Composer dependency resolution
        // but must not trigger another npm build.
        $output = '';
        $updater->updateWorkspace($this->backend, $progress);
        self::assertStringNotContainsString('qualified build ', $output);
        self::assertSame([], glob($this->backend.'/.symsvel/transactions/*'));
    }

    private function prepareWorkspace(): void
    {
        $phpPackage = $this->root.'/php-package';
        mkdir($phpPackage);
        $this->writePhpPackage('1.0.0');
        $this->writeNpmPackage('1.0.0');
        $back = $this->createRepository('back');
        mkdir($back.'/scripts');
        file_put_contents($back.'/native.txt', 'before');
        file_put_contents($back.'/composer.json', json_encode([
            'name' => 'symsvel-test/workspace',
            'require' => ['symsvel-test/versioned' => '^1.0'],
            'repositories' => [
                ['type' => 'path', 'url' => '../php-package', 'options' => ['symlink' => false]],
                ['packagist.org' => false],
            ],
            'config' => ['allow-plugins' => false],
            'scripts' => ['post-update-cmd' => ['@php scripts/mutate.php']],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        // A genuine Composer script performs the database/receipt mutation. It
        // represents a late post-migration failure without needing a Symfony host.
        file_put_contents($back.'/scripts/mutate.php', <<<'PHP'
<?php
$root = dirname(__DIR__, 2);
$url = getenv('DATABASE_URL');
if (!is_string($url) || !str_starts_with($url, 'sqlite:////')) {
    throw new RuntimeException('Expected pinned absolute SQLite DSN.');
}
$db = new PDO('sqlite:'.rawurldecode(substr($url, strlen('sqlite:///'))));
$db->exec("UPDATE records SET value='after'");
$db->exec('CREATE TABLE IF NOT EXISTS added (id INTEGER)');
file_put_contents($root.'/.symsvel/migrations.json', '{"schema":1,"entries":[]}');
PHP);
        $this->commit($back);
        $this->runProcess(['git', 'clone', '--branch', 'dev', $back, $this->backend]);
        (new Filesystem())->remove($this->backend.'/.git');
        ProjectChannel::write($this->backend, ProjectChannel::DEV);
        $manifest = new ComponentManifest($this->backend);
        $manifest->set('back', trim($this->runProcess(['git', 'rev-parse', 'HEAD'], $back)), (new ComponentNativeSource())->files($back), (string) file_get_contents($back.'/composer.json'));
        // Back provenance excludes the project Composer document, handled by
        // the native three-way manifest merge.
        $entry = $manifest->get('back');
        unset($entry['files']['composer.json']);
        $manifest->set('back', $entry['revision'], $entry['files'], $entry['composer']);
        $this->runProcess(['composer', 'update', '--no-scripts', '--no-interaction'], $this->backend);
        mkdir($this->root.'/.symsvel');
        file_put_contents($this->root.'/.symsvel/migrations.json', "{\"schema\":1,\"entries\":{}}\n");
        mkdir($this->backend.'/var', 0775, true);
        file_put_contents($this->backend.'/.env.local', "APP_ENV=dev\nSYMSVEL_BACK_ORIGIN=http://api.choralys.local\nDATABASE_URL=\"sqlite:///%kernel.project_dir%/var/test.sqlite\"\n");
        $this->query("PRAGMA journal_mode=WAL; CREATE TABLE records (value TEXT); INSERT INTO records VALUES ('before');");
        foreach (['bo', 'app', 'front'] as $scope) {
            $remote = $this->createRepository($scope);
            file_put_contents($remote.'/native.txt', 'before');
            $this->writeInterfaceManifest($remote, '1.0.0');
            file_put_contents($remote.'/build.cjs', <<<'JS'
const fs = require('node:fs');
const path = require('node:path');
const scope = path.basename(process.cwd());
const native = fs.readFileSync('native.txt', 'utf8');
const dependency = require('fixture-dependency/package.json').version;
if (process.env.PUBLIC_API_URL !== 'http://api.choralys.local') process.exit(19);
fs.mkdirSync('build', { recursive: true });
fs.writeFileSync('build/index.html', [native, dependency, process.env.PUBLIC_API_URL].join('|'));
if (fs.existsSync('.fail-build')) {
  console.error('injected app build failure');
  process.exit(17);
}
console.log('qualified build ' + scope + ': ' + native);
JS);
            $this->runProcess(['npm', 'install', '--package-lock-only', '--offline', '--ignore-scripts', '--no-audit', '--no-fund'], $remote);
            $this->commit($remote);
            $target = $this->root.'/'.$scope;
            $this->runProcess(['git', 'clone', '--branch', 'dev', $remote, $target]);
            (new Filesystem())->remove($target.'/.git');
            $manifest->set($scope, trim($this->runProcess(['git', 'rev-parse', 'HEAD'], $remote)), (new ComponentNativeSource())->files($remote));
            file_put_contents($target.'/project.txt', 'keep '.$scope);
            file_put_contents($target.'/.env.local', "PUBLIC_API_URL=http://api.choralys.local\n");
            $this->runProcess(['npm', 'ci', '--offline', '--no-audit', '--no-fund'], $target);
            $this->runProcess(['npm', 'run', 'build'], $target, ['PUBLIC_API_URL' => 'http://api.choralys.local']);
        }
    }

    private function publishUpgrade(): void
    {
        $this->writePhpPackage('1.1.0');
        $this->writeNpmPackage('1.1.0');
        file_put_contents($this->repositories['back'].'/native.txt', 'after');
        $this->commit($this->repositories['back']);
        foreach (['bo', 'app'] as $scope) {
            $remote = $this->repositories[$scope];
            file_put_contents($remote.'/native.txt', 'after');
            $this->writeInterfaceManifest($remote, '1.1.0');
            $this->runProcess(['npm', 'install', '--package-lock-only', '--offline', '--ignore-scripts', '--no-audit', '--no-fund'], $remote);
            $this->commit($remote);
        }
    }

    private function writePhpPackage(string $version): void
    {
        file_put_contents($this->root.'/php-package/composer.json', json_encode([
            'name' => 'symsvel-test/versioned', 'version' => $version, 'type' => 'library',
        ], JSON_THROW_ON_ERROR));
    }

    private function writeNpmPackage(string $version): void
    {
        $directory = $this->root.'/npm-package';
        if (!is_dir($directory)) {
            mkdir($directory);
        }
        file_put_contents($directory.'/package.json', json_encode([
            'name' => 'fixture-dependency', 'version' => $version,
        ], JSON_THROW_ON_ERROR));
        $this->runProcess(['npm', 'pack', '--offline', '--pack-destination', $this->root], $directory);
    }

    private function writeInterfaceManifest(string $directory, string $version): void
    {
        file_put_contents($directory.'/package.json', json_encode([
            'name' => 'fixture-interface', 'version' => '1.0.0', 'private' => true,
            'scripts' => ['build' => 'node build.cjs'],
            'dependencies' => ['fixture-dependency' => 'file:../fixture-dependency-'.$version.'.tgz'],
        ], JSON_THROW_ON_ERROR));
    }

    private function createRepository(string $scope): string
    {
        $directory = $this->root.'/upstream-'.$scope;
        mkdir($directory);
        $this->runProcess(['git', 'init', '-b', 'dev'], $directory);
        $this->repositories[$scope] = $directory;
        return $directory;
    }

    private function commit(string $directory): void
    {
        $this->runProcess(['git', 'add', '.'], $directory);
        $this->runProcess(['git', '-c', 'user.name=CI', '-c', 'user.email=ci@example.test', 'commit', '-m', 'fixture revision'], $directory);
    }

    private function query(string $sql): string
    {
        return trim($this->runProcess(['sqlite3', $this->backend.'/var/test.sqlite', $sql]));
    }

    private function installedVersion(): string
    {
        $data = json_decode((string) file_get_contents($this->backend.'/vendor/composer/installed.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach ($data['packages'] as $package) {
            if ($package['name'] === 'symsvel-test/versioned') {
                return $package['version'];
            }
        }
        self::fail('Expected installed Composer package.');
    }

    private function npmVersion(string $scope): string
    {
        return json_decode((string) file_get_contents($this->root.'/'.$scope.'/node_modules/fixture-dependency/package.json'), true, 512, JSON_THROW_ON_ERROR)['version'];
    }

    private function runProcess(array $command, ?string $cwd = null, array $environment = []): string
    {
        $process = new Process($command, $cwd, $environment);
        $process->setTimeout(120);
        $process->mustRun();
        return $process->getOutput();
    }
}
