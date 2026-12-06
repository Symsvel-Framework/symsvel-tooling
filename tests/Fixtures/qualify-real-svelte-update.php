<?php

declare(strict_types=1);

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use SymSvel\Tooling\Update\BackendNativeUpdater;
use SymSvel\Tooling\Update\ComponentManifest;
use SymSvel\Tooling\Update\ComponentNativeSource;
use SymSvel\Tooling\Update\ProjectChannel;

require dirname(__DIR__, 2).'/vendor/autoload.php';

if ($argc !== 5) {
    throw new RuntimeException('Expected BO, App, Front and Documents checkouts.');
}
$filesystem = new Filesystem();
$toolingAutoload = realpath(dirname(__DIR__, 2).'/vendor/autoload.php');
$sources = [];
foreach (['bo', 'app', 'front', 'documents'] as $index => $scope) {
    $source = realpath($argv[$index + 1]);
    if ($source === false || !is_dir($source)) {
        throw new RuntimeException('Missing qualified checkout: '.$scope);
    }
    $sources[$scope] = $source;
}
$root = sys_get_temp_dir().'/symsvel-real-svelte-'.bin2hex(random_bytes(8));
$backend = $root.'/backend';
mkdir($root, 0700, true);
$origin = 'https://api.qualification.example.test';

function executeProcess(array $command, string $cwd, array $environment = []): string
{
    $process = new Process($command, $cwd, $environment);
    $process->setTimeout(600);
    $process->run();
    if (!$process->isSuccessful()) {
        fwrite(STDERR, $process->getOutput().$process->getErrorOutput());
        throw new RuntimeException('Process failed: '.implode(' ', $command));
    }
    return $process->getOutput();
}

function verify(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function revision(string $directory): string
{
    return trim(executeProcess(['git', 'rev-parse', 'HEAD'], $directory));
}

function commitFixture(string $directory): void
{
    executeProcess(['git', 'add', '.'], $directory);
    executeProcess(['git', '-c', 'user.name=CI', '-c', 'user.email=ci@example.test', 'commit', '-m', 'qualification fixture'], $directory);
}

/** Hash all generated static files, including hidden deployment files. */
function staticFingerprint(string $directory): array
{
    $result = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->isFile()) {
            $result[substr($file->getPathname(), strlen($directory) + 1)] = hash_file('sha256', $file->getPathname());
        }
    }
    ksort($result);
    return $result;
}

try {
    // Only the frontend sources of the official Documents checkout are used.
    // The local Composer package deliberately has no Symfony runtime or migrations:
    // this fixture exercises real Svelte assembly, not the backend business API.
    $package = $root.'/documents-fixture';
    mkdir($package.'/back', 0700, true);
    mkdir($package.'/docs/dev', 0700, true);
    foreach (['bo', 'app', 'front'] as $scope) {
        $filesystem->mirror($sources['documents'].'/'.$scope.'/src', $package.'/'.$scope.'/src');
    }
    file_put_contents($package.'/module.json', json_encode([
        'schema' => 1, 'name' => 'Documents', 'components' => [
            'back' => 'back', 'bo' => 'bo', 'app' => 'app', 'front' => 'front',
        ], 'documentation' => ['dev' => 'docs/dev'],
        'dependencies' => [], 'extensions' => [], 'tables' => [],
    ], JSON_THROW_ON_ERROR));
    // Composer mirrors empty directories inconsistently: use explicit files.
    file_put_contents($package.'/back/fixture.txt', 'frontend qualification only');
    file_put_contents($package.'/docs/dev/index.md', '# Frontend qualification');
    file_put_contents($package.'/composer.json', json_encode([
        'name' => 'symsvel-framework/module-documents', 'version' => '1.0.0', 'type' => 'library',
    ], JSON_THROW_ON_ERROR));

    $upstream = $root.'/upstream-back';
    mkdir($upstream.'/scripts', 0700, true);
    file_put_contents($upstream.'/composer.json', json_encode([
        'name' => 'symsvel-test/svelte-workspace',
        'require' => ['symsvel-framework/module-documents' => '1.0.0'],
        'repositories' => [
            ['type' => 'path', 'url' => '../documents-fixture', 'options' => ['symlink' => false]],
            ['packagist.org' => false],
        ],
        'config' => ['allow-plugins' => false],
        'scripts' => ['post-update-cmd' => ['@php scripts/sync.php']],
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    file_put_contents($upstream.'/scripts/sync.php', '<?php require '.var_export($toolingAutoload, true).'; (new \SymSvel\Tooling\Module\SvelteModuleSynchronizer())->sync(dirname(__DIR__));');
    executeProcess(['git', 'init', '-b', 'dev'], $upstream);
    commitFixture($upstream);
    executeProcess(['git', 'clone', '--branch', 'dev', $upstream, $backend], $root);
    $filesystem->remove($backend.'/.git');
    ProjectChannel::write($backend, ProjectChannel::DEV);
    $manifest = new ComponentManifest($backend);
    $manifest->set('back', revision($upstream), ['scripts/sync.php' => hash_file('sha256', $upstream.'/scripts/sync.php')], (string) file_get_contents($upstream.'/composer.json'));
    file_put_contents($backend.'/.env.local', "APP_ENV=dev\nSYMSVEL_BACK_ORIGIN=".$origin."\n");
    executeProcess(['composer', 'update', '--no-scripts', '--no-interaction'], $backend);
    $repositories = ['back' => $upstream];

    foreach (['bo', 'app', 'front'] as $scope) {
        // Copy the exact pinned host into a local repository. No upstream
        // checkout or consumer project is mutated by the qualification.
        $remote = $root.'/upstream-'.$scope;
        executeProcess(['git', 'clone', '--no-local', $sources[$scope], $remote], $root);
        executeProcess(['git', 'checkout', '-B', 'dev', revision($sources[$scope])], $remote);
        $repositories[$scope] = $remote;
        $directory = $root.'/'.$scope;
        executeProcess(['git', 'clone', '--branch', 'dev', $remote, $directory], $root);
        $filesystem->remove($directory.'/.git');
        $manifest->set($scope, revision($remote), (new ComponentNativeSource())->files($remote));
        file_put_contents($directory.'/qualification-local.txt', 'preserve '.$scope);
        // Initial sources have no runtime tree or PUBLIC_API_URL. The global
        // update must publish configuration and invoke npm ci + actual Vite.
    }

    $output = '';
    $progress = static function (string $message) use (&$output): void {
        $output .= $message;
        echo $message;
    };
    $updater = new BackendNativeUpdater(new ComponentNativeSource($repositories));
    $updater->updateWorkspace($backend, $progress);
    $fingerprints = [];
    foreach (['bo', 'app', 'front'] as $scope) {
        $directory = $root.'/'.$scope;
        verify(file_get_contents($directory.'/.env.local') === "PUBLIC_API_URL=".$origin."\n", 'Wrong API configuration: '.$scope);
        verify(file_get_contents($directory.'/qualification-local.txt') === 'preserve '.$scope, 'Local customization lost: '.$scope);
        foreach (['index.html', '.htaccess', 'robots.txt'] as $asset) {
            verify(is_file($directory.'/build/'.$asset), 'Missing static asset: '.$scope.'/'.$asset);
        }
        foreach (['en', 'fr'] as $locale) {
            verify(hash_file('sha256', $directory.'/src/lib/translations/documents/'.$locale.'.ts') === hash_file('sha256', $sources['documents'].'/'.$scope.'/src/lib/translations/'.$locale.'.ts'), 'Dictionary mismatch: '.$scope.'/'.$locale);
        }
        verify(hash_file('sha256', $directory.'/src/lib/modules/documents/DocumentViewer.svelte') === hash_file('sha256', $sources['documents'].'/'.$scope.'/src/lib/modules/documents/DocumentViewer.svelte'), 'Documents source mismatch: '.$scope);
        $found = false;
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory.'/build', FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && $file->getExtension() === 'js' && str_contains((string) file_get_contents($file->getPathname()), $origin)) {
                $found = true;
                break;
            }
        }
        verify($found, 'Configured API origin absent from compiled JS: '.$scope);
        verify($manifest->get($scope)['revision'] === revision($repositories[$scope]), 'Wrong provenance: '.$scope);
        $fingerprints[$scope] = staticFingerprint($directory.'/build');
    }

    // Make a native BO change and a deliberate late App build failure in local
    // fixture repositories. Front is unchanged, and the previous actual builds
    // must be restored byte for byte.
    file_put_contents($repositories['bo'].'/qualification-native.txt', 'new native BO file');
    commitFixture($repositories['bo']);
    $appPackage = $repositories['app'].'/package.json';
    $json = json_decode((string) file_get_contents($appPackage), true, 512, JSON_THROW_ON_ERROR);
    $json['scripts']['build'] = 'node -e "process.exit(17)"';
    file_put_contents($appPackage, json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
    commitFixture($repositories['app']);
    $before = file_get_contents($backend.'/.symsvel/components.json');
    $output = '';
    try {
        $updater->updateWorkspace($backend, $progress);
        throw new LogicException('Expected late App build failure.');
    } catch (RuntimeException $error) {
        verify(str_contains($error->getMessage(), 'dependencies restored') && str_contains($error->getMessage(), 'npm run build'), 'Unexpected rollback diagnostic: '.$error->getMessage());
    }
    verify(file_get_contents($backend.'/.symsvel/components.json') === $before, 'Provenance not restored.');
    verify(!file_exists($root.'/bo/qualification-native.txt'), 'BO native addition not rolled back.');
    foreach (['bo', 'app', 'front'] as $scope) {
        verify(staticFingerprint($root.'/'.$scope.'/build') === $fingerprints[$scope], 'Static rollback mismatch: '.$scope);
    }
    verify(glob($backend.'/.symsvel/transactions/*') === [], 'Residual transaction.');
    echo "Real BO/App/Front + Documents assembly, API origin and static rollback qualified.\n";
} finally {
    $filesystem->remove($root);
}
