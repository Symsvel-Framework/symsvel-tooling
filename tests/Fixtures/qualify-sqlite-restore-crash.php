<?php

declare(strict_types=1);

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;
use SymSvel\Tooling\Composer\ComposerTransactionRunner;
use SymSvel\Tooling\Update\WorkspaceCleanupRegistry;
use SymSvel\Tooling\Update\WorkspaceSqliteIntegrity;
use SymSvel\Tooling\Update\WorkspaceTransactionLock;
use SymSvel\Tooling\Update\WorkspaceTransactionLockException;

require dirname(__DIR__, 2).'/vendor/autoload.php';

function check(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new LogicException($reason);
    }
}

check(PHP_OS_FAMILY === 'Linux' && getenv('GITHUB_ACTIONS') === 'true'
    && getenv('RUNNER_ENVIRONMENT') === 'github-hosted'
    && getenv('DATABASE_URL') === false && !isset($_ENV['DATABASE_URL'], $_SERVER['DATABASE_URL'])
    && function_exists('posix_kill'), 'sqlite_crash.isolated_ci_required');

if (($argv[1] ?? '') === 'child') {
    $root = realpath($argv[2] ?? '');
    check($argc === 3 && $root !== false && dirname($root) === realpath(sys_get_temp_dir())
        && preg_match('/^symsvel-sqlite-crash-[a-f0-9]{16}$/D', basename($root)) === 1
        && is_file($root.'/pause.so') && is_file($root.'/backend/fixture.sqlite')
        && !file_exists($root.'/barrier'), 'sqlite_crash.invalid_child_fixture');
    $backend = $root.'/backend';
    $database = $backend.'/fixture.sqlite';
    $runner = new ComposerTransactionRunner(commandRunner: static function () use ($root, $backend, $database): void {
        $db = new PDO('sqlite:'.$database);
        $db->exec("UPDATE fixture SET value='after' WHERE id=1; CREATE TABLE added (id INTEGER)");
        $db = null;
        file_put_contents($backend.'/composer.lock', '{"mutated":true}');
        // Enable the test shim only after the actual checkpoint and mutation.
        foreach ([
            'LD_PRELOAD' => $root.'/pause.so',
            'SYMSVEL_SQLITE_FIXTURE_TARGET' => $database,
            'SYMSVEL_SQLITE_FIXTURE_BARRIER' => $root.'/barrier',
        ] as $key => $value) {
            putenv($key.'='.$value);
            $_ENV[$key] = $_SERVER[$key] = $value;
        }
        throw new RuntimeException('sqlite_crash.deliberate_late_failure');
    });
    $runner->run($backend, ['update', 'existing']);
    throw new LogicException('sqlite_crash.unexpected_child_success');
}

check($argc === 1 && getenv('LD_PRELOAD') === false, 'sqlite_crash.invalid_invocation');
$root = sys_get_temp_dir().'/symsvel-sqlite-crash-'.bin2hex(random_bytes(8));
$backend = $root.'/backend';
$database = $backend.'/fixture.sqlite';
$child = null;
$nativePid = null;
$sqlite = (new ExecutableFinder())->find('sqlite3');
check(is_string($sqlite), 'sqlite_crash.native_client_missing');
$sqlite = realpath($sqlite);
check(is_string($sqlite), 'sqlite_crash.native_client_missing');

try {
    check(mkdir($backend.'/vendor/composer', 0700, true), 'sqlite_crash.mkdir');
    $compile = new Process(['cc', '-shared', '-fPIC', '-Wall', '-Wextra', '-Werror',
        '-o', $root.'/pause.so', __DIR__.'/sqlite-restore-pause.c', '-ldl'], timeout: 60);
    $compile->mustRun();
    file_put_contents($backend.'/composer.json', '{"require":{"existing":"1.0"}}');
    file_put_contents($backend.'/composer.lock', '{"packages":[{"name":"existing"}]}');
    file_put_contents($backend.'/vendor/composer/installed.json', '{"packages":[]}');
    file_put_contents($backend.'/.env.local', 'DATABASE_URL="sqlite:///%kernel.project_dir%/fixture.sqlite"'."\n");

    $db = new PDO('sqlite:'.$database);
    $db->exec("PRAGMA journal_mode=DELETE; PRAGMA synchronous=FULL; PRAGMA page_size=4096;
        CREATE TABLE fixture (id INTEGER PRIMARY KEY, value TEXT, payload BLOB);
        INSERT INTO fixture VALUES (1,'before',randomblob(2048));");
    $db->beginTransaction();
    for ($i = 2; $i <= 4096; ++$i) {
        $db->exec("INSERT INTO fixture VALUES ($i,'baseline',randomblob(2048))");
    }
    $db->commit();
    $db = null;
    $original = WorkspaceSqliteIntegrity::fingerprint($database);
    $child = new Process([PHP_BINARY, __FILE__, 'child', $root], $backend, timeout: 90);
    $child->start();
    $deadline = microtime(true) + 35;
    $record = null;
    do {
        clearstatcache();
        if (is_file($root.'/barrier')) {
            $bytes = file_get_contents($root.'/barrier');
            if (preg_match('/^([1-9][0-9]*) ([1-9][0-9]*)\n$/D', $bytes, $match) === 1) {
                $pid = (int) $match[1];
                $status = @file_get_contents('/proc/'.$pid.'/status');
                if (is_string($status) && preg_match('/^State:\s+T\b/m', $status) === 1
                    && @readlink('/proc/'.$pid.'/exe') === $sqlite
                    && preg_match('/^PPid:\s+'.(int) $child->getPid().'\s*$/m', $status) === 1) {
                    $nativePid = $pid;
                    $record = $match;
                    break;
                }
            }
        }
        if (!$child->isRunning()) {
            break;
        }
        usleep(10000);
    } while (microtime(true) < $deadline);
    check($record !== null && $nativePid !== null, 'sqlite_crash.native_write_barrier_not_reached');
    check((int) $record[2] < filesize($database) && is_file($database.'-journal')
        && filesize($database.'-journal') > 0, 'sqlite_crash.incomplete_native_write_not_proven');

    $journals = glob($backend.'/.symsvel/transactions/*/database-recovery.json');
    check(count($journals) === 1, 'sqlite_crash.missing_evidence');
    $journalPath = $journals[0];
    $journalBytes = file_get_contents($journalPath);
    $journal = json_decode($journalBytes, true, 16, JSON_THROW_ON_ERROR);
    $directory = dirname($journalPath);
    $archive = $directory.'/'.$journal['checkpoint']['file'];
    check($journal['state'] === 'restoring'
        && $journal['checkpoint']['integrity'] === $original
        && hash_file('sha256', $archive) === $journal['checkpoint']['sha256'], 'sqlite_crash.invalid_evidence');

    // The native client is suspended inside a successful target write.
    // Kill the orchestrator first, then that exact stopped descendant.
    $child->signal(9);
    try {
        $child->wait();
    } catch (ProcessSignaledException) {
        // Expected SIGKILL.
    }
    check(!$child->isRunning(), 'sqlite_crash.coordinator_survived');
    check(posix_kill($nativePid, 9), 'sqlite_crash.client_kill_failed');
    $deadline = microtime(true) + 10;
    do {
        $status = @file_get_contents('/proc/'.$nativePid.'/status');
        if ($status === false || preg_match('/^State:\s+Z\b/m', $status) === 1) {
            $nativePid = null;
            break;
        }
        usleep(10000);
    } while (microtime(true) < $deadline);
    check($nativePid === null, 'sqlite_crash.client_survived');

    check(file_get_contents($journalPath) === $journalBytes
        && hash_file('sha256', $archive) === $journal['checkpoint']['sha256']
        && WorkspaceTransactionLock::interruptedTransaction($backend) === $journal['transaction'],
        'sqlite_crash.evidence_changed');
    try {
        WorkspaceTransactionLock::run($backend, static function (): void {
            throw new LogicException('sqlite_crash.unexpected_mutation');
        });
        throw new LogicException('sqlite_crash.marker_ignored');
    } catch (WorkspaceTransactionLockException $error) {
        check($error->reason === 'interrupted', 'sqlite_crash.wrong_lock_reason');
    }
    $registry = new WorkspaceCleanupRegistry($backend);
    try {
        $registry->enqueue([$directory]);
    } catch (RuntimeException) {
        check(is_file($archive), 'sqlite_crash.archive_removed');
        $refused = true;
    }
    check(($refused ?? false) === true, 'sqlite_crash.cleanup_enqueued');

    // SQLite itself may recover its hot rollback journal on the first read.
    // That is not an application transaction recovery or acknowledgement.
    $db = new PDO('sqlite:'.$database);
    check($db->query('PRAGMA integrity_check')->fetchColumn() === 'ok', 'sqlite_crash.database_corrupt');
    check($db->query('SELECT value FROM fixture WHERE id=1')->fetchColumn() === 'after',
        'sqlite_crash.uncommitted_restore_not_rolled_back');
    check((int) $db->query("SELECT COUNT(*) FROM sqlite_master WHERE name='added'")->fetchColumn() === 1,
        'sqlite_crash.mutated_schema_not_preserved');
    $db = null;
    check(WorkspaceSqliteIntegrity::fingerprint($archive) === $original
        && WorkspaceTransactionLock::interruptedTransaction($backend) === $journal['transaction'],
        'sqlite_crash.final_evidence');
    echo "SQLite native restore interrupted after a real target write: hot journal recovery, checkpoint and blocked workspace verified.\n";
} finally {
    if ($nativePid !== null && @readlink('/proc/'.$nativePid.'/exe') === $sqlite) {
        @posix_kill($nativePid, 9);
    }
    if ($child !== null && $child->isRunning()) {
        $child->stop(0, 9);
    }
    (new Filesystem())->remove($root);
}
