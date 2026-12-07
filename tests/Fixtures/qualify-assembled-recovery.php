<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;
use SymSvel\Tooling\Update\WorkspaceDatabaseBackup;
use SymSvel\Tooling\Update\WorkspaceDatabaseRecoveryJournal;
use SymSvel\Tooling\Update\WorkspaceTransactionLock;

function verify(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$backend = realpath($argv[1] ?? '');
$cli = realpath($argv[2] ?? '');
verify(getenv('GITHUB_ACTIONS') === 'true' && $backend !== false && basename($backend) === 'backend'
    && $cli !== false && is_file($cli) && is_file($backend.'/vendor/autoload.php'), 'Isolated assembled CI fixture required');
require $backend.'/vendor/autoload.php';

$workspace = dirname($backend);
$marker = $workspace.'/.symsvel/development-transaction.lock';
$database = $backend.'/recovery-qualification.sqlite';
$source = $backend.'/recovery-qualification.txt';
$directory = $backend.'/.symsvel/transactions/'.str_repeat('c', 32);
$url = 'sqlite://'.$database;
$mode = $argv[3] ?? 'parent';

if ($mode === 'interrupt') {
    verify(is_file($database) && is_file($source) && !file_exists($directory), 'Fresh interruption fixture required');
    WorkspaceTransactionLock::run($backend, static function (WorkspaceTransactionLock $held) use ($backend, $database, $source, $directory, $url): void {
        verify(mkdir($directory, 0700, true), 'Cannot create checkpoint directory');
        $journal = new WorkspaceDatabaseRecoveryJournal($directory, $held->transactionId($backend), ['driver'=>'pdo_sqlite','path'=>$database]);
        $checkpoint = (new WorkspaceDatabaseBackup(true))->capture($backend, $url, null, $directory);
        $journal->captured($checkpoint);
        $journal->beforeRestore($checkpoint);
        $db = new PDO('sqlite:'.$database);
        $db->exec("UPDATE fixture SET value = 'interrupted'");
        $db = null;
        file_put_contents($source, 'interrupted');
        // Abrupt interpreter exit, as in the guard's independent-process tests.
        // No real external writer or database is involved.
        exit(0);
    });
    throw new RuntimeException('Interruption did not exit inside the guard');
}

verify($mode === 'parent' && !file_exists($marker) && !file_exists($database) && !file_exists($source)
    && !file_exists($directory), 'Refusing a non-fresh fixture');
$db = new PDO('sqlite:'.$database);
$db->exec("CREATE TABLE fixture (value TEXT NOT NULL); INSERT INTO fixture VALUES ('original')");
$db = null;
file_put_contents($source, 'original');

function value(string $path): string
{
    $db = new PDO('sqlite:'.$path);
    return (string) $db->query('SELECT value FROM fixture')->fetchColumn();
}

function recovery(string $cwd, string $cli, array $args, int $expected, string $locale = 'en'): array
{
    $p = new Process([PHP_BINARY, $cli, ...$args], $cwd, ['LC_ALL'=>$locale]);
    $p->setTimeout(45);
    $actual = $p->run();
    verify($actual === $expected, 'Unexpected CLI status '.json_encode($args).': '.$actual."\n".$p->getOutput().$p->getErrorOutput());
    return [$p->getOutput(), $p->getErrorOutput()];
}

[$idle] = recovery($workspace, $cli, ['recovery:status'], 0);
verify(str_contains($idle, 'No interrupted development transaction') && !file_exists($marker), 'Idle status must not create marker');
recovery($workspace, $cli, ['recovery:status', '--invalid'], 2);

WorkspaceTransactionLock::run($backend, static function (WorkspaceTransactionLock $held) use ($backend, $workspace, $cli, $marker): void {
    $id = $held->transactionId($backend);
    $before = file_get_contents($marker);
    [, $error] = recovery($workspace, $cli, ['recovery:status'], 1);
    verify(str_contains($error, 'Another SymSvel transaction'), 'Active transaction status must be refused');
    [, $error] = recovery($backend, $cli, ['recovery:finalize', '--transaction='.$id, '--writers-stopped', '--verified-workspace', '--verified-database'], 1);
    verify(str_contains($error, 'Another SymSvel transaction'), 'Active transaction acknowledgement must be refused');
    verify(file_get_contents($marker) === $before, 'Active marker was changed');
});

$child = new Process([PHP_BINARY, __FILE__, $backend, $cli, 'interrupt'], $backend);
$child->setTimeout(60);
$child->mustRun();
$originalMarker = file_get_contents($marker);
verify(preg_match('/^active:([a-f0-9]{32})\n$/D', $originalMarker, $match) === 1, 'Interrupted marker missing');
$id = $match[1];
$journalPath = $directory.'/database-recovery.json';
$journalBytes = file_get_contents($journalPath);
$journal = json_decode($journalBytes, true, 16, JSON_THROW_ON_ERROR);
verify($journal['transaction'] === $id && $journal['state'] === 'restoring', 'Unexpected persisted recovery evidence');
$archive = $directory.'/'.$journal['checkpoint']['file'];
$archiveHash = hash_file('sha256', $archive);
verify($archiveHash === $journal['checkpoint']['sha256'] && value($archive) === 'original', 'Native SQLite checkpoint mismatch');

foreach (['fr_FR', 'de_DE'] as $locale) {
    [$out, $error] = recovery($workspace, $cli, ['recovery:status'], 1, $locale);
    verify($error === '' && str_contains($out, $id) && str_contains($out, basename($directory)) && str_contains($out, '--verified-database'), 'Incomplete evidence status');
    verify(str_contains($out, $locale === 'fr_FR' ? 'SHA-256 du dump conforme' : 'archive SHA-256 matches'), 'Incorrect recovery translation/fallback');
    verify(!str_contains($out, $database), 'Recovery output exposed database path');
}

$flags = ['--transaction='.$id, '--writers-stopped', '--verified-workspace'];
recovery($backend, $cli, ['recovery:finalize', '--transaction='.$id, '--writers-stopped'], 2);
[, $error] = recovery($backend, $cli, ['recovery:finalize', ...$flags], 1);
verify(str_contains($error, '--verified-database'), 'Missing database confirmation not diagnosed');
$stale = str_repeat($id[0] === 'a' ? 'b' : 'a', 32);
[, $error] = recovery($backend, $cli, ['recovery:finalize', '--transaction='.$stale, '--writers-stopped', '--verified-workspace', '--verified-database'], 1);
verify(str_contains($error, 'no longer matches'), 'Stale ID not rejected');
$pending = dirname($marker).'/migration-recovery.json';
file_put_contents($pending, '{}');
[, $error] = recovery($backend, $cli, ['recovery:finalize', ...$flags, '--verified-database'], 1);
verify(str_contains($error, 'recovery journal is still present'), 'Pending migration not rejected');
unlink($pending);
verify(file_get_contents($marker) === $originalMarker && value($database) === 'interrupted' && file_get_contents($source) === 'interrupted', 'Refused operations changed workspace or database');

// Actual manual recovery of our disposable fixture, separate from acknowledgement.
(new WorkspaceDatabaseBackup(true))->restore($url, ['driver'=>'sqlite','path'=>$archive,'integrity'=>$journal['checkpoint']['integrity']]);
file_put_contents($source, 'original');
verify(value($database) === 'original' && file_get_contents($source) === 'original', 'Manual fixture recovery failed');
[$out] = recovery($backend, $cli, ['recovery:finalize', ...$flags, '--verified-database'], 0, 'fr_FR');
verify(str_contains($out, 'acquittée') && is_file($marker) && file_get_contents($marker) === '', 'Marker acknowledgement failed');
verify(hash_file('sha256', $archive) === $archiveHash && file_get_contents($journalPath) === $journalBytes, 'Evidence altered or deleted');
recovery($workspace, $cli, ['recovery:status'], 0);
WorkspaceTransactionLock::run($backend, static function (): void {});
verify(file_get_contents($marker) === '' && value($database) === 'original' && file_get_contents($source) === 'original', 'Recovery did not leave a usable guard and verified fixture');

echo "Assembled Back + CLI recovery qualification passed.\n";
