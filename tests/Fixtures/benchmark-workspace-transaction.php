<?php

declare(strict_types=1);

use SymSvel\Tooling\Composer\ComposerTransactionRunner;
use SymSvel\Tooling\Filesystem\NativeTreeRemoval;
use SymSvel\Tooling\Update\WorkspaceDiagnostic;

require dirname(__DIR__, 2).'/vendor/autoload.php';

// CI-only synthetic workspace. Never accept a project path or external DB target.
$mode = $argv[1] ?? '';
if (!in_array($mode, ['commit', 'rollback'], true) || count($argv) !== 2
    || PHP_OS_FAMILY !== 'Linux' || !is_readable('/proc/self/io')
    || getenv('DATABASE_URL') !== false || isset($_SERVER['DATABASE_URL']) || isset($_ENV['DATABASE_URL'])) {
    throw new LogicException('Invalid isolated benchmark environment');
}

function ensure(bool $condition, string $identity): void
{
    if (!$condition) {
        throw new LogicException($identity);
    }
}

function writeFixture(string $path, string $value): void
{
    $parent = dirname($path);
    ensure(is_dir($parent) || mkdir($parent, 0700, true), 'fixture.mkdir');
    ensure(file_put_contents($path, $value) === strlen($value), 'fixture.write');
}

function inventory(string $root): array
{
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        ensure($file->isFile() && !$file->isLink(), 'fixture.regular_file');
        $relative = substr($file->getPathname(), strlen($root) + 1);
        $files[$relative] = [$file->getSize(), hash_file('sha256', $file->getPathname()), $file->getPerms() & 0777];
    }
    ksort($files);
    return $files;
}

function ioCounters(): array
{
    $raw = file_get_contents('/proc/self/io');
    ensure(is_string($raw), 'measurement.proc_io');
    $values = [];
    foreach (['rchar', 'wchar', 'read_bytes', 'write_bytes'] as $name) {
        ensure(preg_match('/^'.$name.': (\d+)$/m', $raw, $matches) === 1, 'measurement.io_counter');
        $values[$name] = (int) $matches[1];
    }
    return $values;
}

function ioDelta(array $start, array $end): array
{
    $delta = [];
    foreach ($start as $name => $value) {
        $delta[$name] = $end[$name] - $value;
    }
    return $delta;
}

function checkpointSize(string $directory): array
{
    $files = 0;
    $bytes = 0;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
        ensure($file->isFile() && !$file->isLink(), 'checkpoint.regular_file');
        ++$files;
        $bytes += $file->getSize();
    }
    return ['files' => $files, 'logical_bytes' => $bytes];
}

$root = sys_get_temp_dir().'/symsvel-benchmark-'.bin2hex(random_bytes(16));
ensure(mkdir($root, 0700), 'fixture.root');
$backend = $root.'/backend';

try {
    writeFixture($backend.'/composer.json', '{"require":{}}');
    writeFixture($backend.'/composer.lock', '{"packages":[],"packages-dev":[]}');
    writeFixture($backend.'/vendor/composer/installed.json', '{"packages":[]}');
    // Many small source/dependency files plus a smaller set of larger assets.
    $trees = [
        'backend/src' => [1000, 2048],
        'backend/vendor/packages' => [6000, 4096],
    ];
    foreach (['bo', 'app', 'front'] as $scope) {
        $trees[$scope.'/src'] = [500, 2048];
        $trees[$scope.'/node_modules/packages'] = [4000, 4096];
        $trees[$scope.'/build/assets'] = [24, 262144];
        $trees[$scope.'/.svelte-kit/generated'] = [100, 2048];
    }
    foreach ($trees as $tree => [$count, $bytes]) {
        for ($i = 0; $i < $count; ++$i) {
            $seed = hash('sha256', $tree.'/'.$i);
            writeFixture($root.'/'.$tree.'/p'.intdiv($i, 50).'/f'.$i.'.dat', str_repeat($seed, intdiv($bytes, strlen($seed))));
        }
    }

    $before = [];
    foreach ($trees as $tree => $_) {
        $before[$tree] = inventory($root.'/'.$tree);
    }
    $manifests = ['composer.json', 'composer.lock'];
    $manifestBefore = [];
    foreach ($manifests as $name) {
        $manifestBefore[$name] = file_get_contents($backend.'/'.$name);
    }
    $changed = $backend.'/src/p0/f0.dat';
    $unchanged = $backend.'/src/p0/f1.dat';
    ensure(touch($unchanged, 1700000000), 'fixture.mtime');
    $initialTime = filemtime($unchanged);

    $callbackCalls = 0;
    $checkpoint = [];
    $captureEnd = $mutationEnd = 0;
    $captureIo = $mutationIo = [];
    $failure = new RuntimeException('fixture.injected_failure');
    $runner = new ComposerTransactionRunner(commandRunner: static function (array $command) use (
        $root, $backend, $mode, $changed, $failure, &$callbackCalls, &$checkpoint, &$captureEnd, &$mutationEnd, &$captureIo, &$mutationIo
    ): void {
        $captureEnd = hrtime(true);
        $captureIo = ioCounters();
        ensure(++$callbackCalls === 1 && $command === ['composer', 'update'], 'fixture.unexpected_command');
        $directories = glob($backend.'/.symsvel/transactions/*', GLOB_ONLYDIR);
        ensure(is_array($directories) && count($directories) === 1, 'checkpoint.count');
        $checkpoint = checkpointSize($directories[0]);
        // Simulate local writes only. Real Composer/npm downloads and builds
        // are deliberately excluded to isolate the transaction overhead.
        writeFixture($changed, 'updated');
        writeFixture($backend.'/composer.json', '{"require":{"fixture":"1.0"}}');
        writeFixture($backend.'/vendor/packages/p0/new.dat', 'new vendor');
        ensure(unlink($backend.'/vendor/packages/p0/f0.dat'), 'fixture.delete_vendor');
        foreach (['bo', 'app', 'front'] as $scope) {
            ensure(is_file($root.'/'.$scope.'/node_modules/packages/p0/f0.dat'), 'fixture.working_copy');
            writeFixture($root.'/'.$scope.'/node_modules/packages/p0/f0.dat', 'changed dependency');
            ensure(unlink($root.'/'.$scope.'/build/assets/p0/f0.dat'), 'fixture.delete_build');
            writeFixture($root.'/'.$scope.'/src/new/deep/new.dat', 'new source');
        }
        $mutationIo = ioCounters();
        $mutationEnd = hrtime(true);
        if ($mode === 'rollback') {
            throw $failure;
        }
    });

    memory_reset_peak_usage();
    $memoryStart = memory_get_usage(true);
    $ioStart = ioCounters();
    $start = hrtime(true);
    try {
        $runner->run($backend, ['update']);
        ensure($mode === 'commit', 'fixture.missing_rollback');
    } catch (Throwable $error) {
        if ($mode !== 'rollback' || WorkspaceDiagnostic::reason($error) !== 'rollback_restored'
            || $error->getPrevious() !== $failure) {
            throw $error;
        }
    }
    $end = hrtime(true);
    $ioEnd = ioCounters();
    $peak = memory_get_peak_usage(true);
    ensure($callbackCalls === 1 && $mutationEnd >= $captureEnd && $captureEnd >= $start, 'measurement.callback');
    ensure($checkpoint['files'] > 20000 && $checkpoint['logical_bytes'] > 80000000, 'measurement.checkpoint_size');
    ensure((glob($backend.'/.symsvel/transactions/*', GLOB_ONLYDIR) ?: []) === [], 'checkpoint.cleanup');
    ensure(file_get_contents($root.'/.symsvel/development-transaction.lock') === '', 'checkpoint.guard_idle');

    clearstatcache();
    ensure(filemtime($unchanged) === $initialTime, 'fixture.unchanged_mtime');
    if ($mode === 'rollback') {
        foreach ($before as $tree => $expected) {
            ensure(inventory($root.'/'.$tree) === $expected, 'rollback.inventory.'.$tree);
        }
        foreach ($manifestBefore as $name => $expected) {
            ensure(file_get_contents($backend.'/'.$name) === $expected, 'rollback.manifest');
        }
        foreach (['bo', 'app', 'front'] as $scope) {
            ensure(!file_exists($root.'/'.$scope.'/src/new'), 'rollback.new_directory');
        }
    } else {
        ensure(file_get_contents($changed) === 'updated', 'commit.source');
        ensure(file_get_contents($backend.'/composer.json') === '{"require":{"fixture":"1.0"}}', 'commit.manifest');
        ensure(is_file($backend.'/vendor/packages/p0/new.dat') && !file_exists($backend.'/vendor/packages/p0/f0.dat'), 'commit.vendor');
        foreach (['bo', 'app', 'front'] as $scope) {
            ensure(file_get_contents($root.'/'.$scope.'/node_modules/packages/p0/f0.dat') === 'changed dependency'
                && !file_exists($root.'/'.$scope.'/build/assets/p0/f0.dat')
                && is_file($root.'/'.$scope.'/src/new/deep/new.dat'), 'commit.interface');
        }
    }

    $sourceFiles = $sourceBytes = 0;
    foreach ($before as $entries) {
        $sourceFiles += count($entries);
        $sourceBytes += array_sum(array_column($entries, 0));
    }
    echo json_encode([
        'mode' => $mode,
        'php' => PHP_VERSION,
        'fixture_files' => $sourceFiles,
        'fixture_logical_bytes' => $sourceBytes,
        'checkpoint' => $checkpoint,
        'pre_command_ms' => round(($captureEnd - $start) / 1e6, 2),
        'fixture_callback_ms' => round(($mutationEnd - $captureEnd) / 1e6, 2),
        'post_command_ms' => round(($end - $mutationEnd) / 1e6, 2),
        'transaction_ms' => round(($end - $start) / 1e6, 2),
        'php_memory_start_bytes' => $memoryStart,
        'php_memory_peak_bytes' => $peak,
        'pre_command_proc_io' => ioDelta($ioStart, $captureIo),
        'post_command_proc_io' => ioDelta($mutationIo, $ioEnd),
        'verified' => true,
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    NativeTreeRemoval::remove($root);
}
