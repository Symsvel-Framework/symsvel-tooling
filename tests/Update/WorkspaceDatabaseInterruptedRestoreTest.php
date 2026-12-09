<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Update;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;
use SymSvel\Tooling\Update\WorkspaceCleanupRegistry;
use SymSvel\Tooling\Update\WorkspaceDatabaseBackup;
use SymSvel\Tooling\Update\WorkspaceSqlClientRouting;
use SymSvel\Tooling\Update\WorkspaceTransactionLock;
use SymSvel\Tooling\Update\WorkspaceTransactionLockException;

/**
 * Actual native restore interrupted after DROP/CREATE DATABASE, on dedicated
 * disposable CI services only. Never run this against a project database.
 */
final class WorkspaceDatabaseInterruptedRestoreTest extends TestCase
{
    public function testMysqlAndMariaDbInterruptedNativeRestoreRetainsEvidence(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('Dedicated Linux SQL interruption fixture.');
        }
        $qualified = 0;
        foreach (['mysql' => 'SYMSVEL_TEST_MYSQL_URL', 'mariadb' => 'SYMSVEL_TEST_MARIADB_URL'] as $driver => $variable) {
            $url = getenv($variable);
            if (!is_string($url) || $url === '') {
                continue;
            }
            $parts = parse_url($url);
            if ($parts === false || ($parts['scheme'] ?? null) !== $driver
                || ($parts['path'] ?? null) !== '/symsvel_rollback_ci'
                || ($parts['host'] ?? null) !== '127.0.0.1'
                || (int) ($parts['port'] ?? 0) !== ($driver === 'mysql' ? 3306 : 3307)) {
                self::fail('Interruption test requires the dedicated local CI database and port.');
            }
            $this->qualifyInterruptedRestore($url, $parts);
            ++$qualified;
        }
        if ($qualified === 0) {
            self::markTestSkipped('Dedicated MySQL/MariaDB integration databases not configured.');
        }
        self::assertGreaterThan(0, $qualified);
    }

    private function qualifyInterruptedRestore(string $url, array $parts): void
    {
        $root = sys_get_temp_dir().'/symsvel-interrupted-restore-'.bin2hex(random_bytes(8));
        $backend = $root.'/backend';
        mkdir($backend, 0700, true);
        mkdir($root.'/baseline');
        $nonce = bin2hex(random_bytes(6));
        $table = 'symsvel_interrupt_'.$nonce;
        $pause = 'SELECT SLEEP(60) AS symsvel_restore_pause_'.$nonce;
        $args = ['mysql', ...WorkspaceSqlClientRouting::mysqlClientOptions('mysql'),
            '--protocol=TCP', '--batch', '--raw', '--skip-column-names',
            '--host='.$parts['host'], '--port='.$parts['port'],
            '--user='.rawurldecode((string) $parts['user'])];
        // The observer must remain connected while the target schema is
        // absent between DROP DATABASE and CREATE DATABASE.
        $env = WorkspaceSqlClientRouting::mysqlEnvironment(rawurldecode((string) ($parts['pass'] ?? '')));
        $sql = static function (string $query) use ($args, $env): string {
            $process = new Process([...$args, '--execute='.$query], null, $env, timeout: 10);
            $process->mustRun();
            return trim($process->getOutput());
        };
        $findPausedConnection = static function () use ($sql, $pause): ?int {
            $value = $sql("SELECT ID FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND INFO LIKE '".$pause."%'");
            return preg_match('/^[0-9]+$/D', $value) ? (int) $value : null;
        };
        $stopPausedConnection = static function (int $id) use ($sql, $findPausedConnection): void {
            if ($findPausedConnection() === $id) {
                $sql('KILL CONNECTION '.$id);
            }
            $deadline = microtime(true) + 10;
            do {
                if ($findPausedConnection() === null
                    && $sql('SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = '.$id) === '0') {
                    return;
                }
                usleep(100000);
            } while (microtime(true) < $deadline);
            throw new \RuntimeException('Fixture SQL connection did not terminate.');
        };
        $backup = new WorkspaceDatabaseBackup(strictDevelopmentRouting: true);
        $baseline = null;
        $child = null;
        $connectionId = null;
        try {
            // Save the original disposable database independently so even the
            // deliberately incomplete test import can be cleaned up afterwards.
            $baseline = $backup->capture($root.'/baseline', $url);
            $sql('CREATE TABLE symsvel_rollback_ci.'.$table.' (id INTEGER PRIMARY KEY); INSERT INTO symsvel_rollback_ci.'.$table.' VALUES (1)');
            $script = <<<'PHP'
require $argv[1];
$backend = $argv[2];
$pause = $argv[3];
$url = getenv('SYMSVEL_INTERRUPTION_FIXTURE_URL');
\SymSvel\Tooling\Update\WorkspaceTransactionLock::run($backend, static function ($lock) use ($backend, $url, $pause): void {
    $directory = $backend.'/.symsvel/transactions/'.str_repeat('a', 32);
    mkdir($directory, 0700, true);
    $backup = new \SymSvel\Tooling\Update\WorkspaceDatabaseBackup(strictDevelopmentRouting: true);
    $journal = new \SymSvel\Tooling\Update\WorkspaceDatabaseRecoveryJournal(
        $directory, $lock->transactionId($backend), ['driver'=>'pdo_mysql','dbname'=>'symsvel_rollback_ci']);
    $checkpoint = $backup->capture($backend, $url, transactionDirectory: $directory);
    // Test-only fault injection: pause after destructive DROP/CREATE and USE,
    // before data and schema import. The captured hash covers this exact dump.
    $dump = file_get_contents($checkpoint['path']);
    $needle = 'USE '.chr(96).'symsvel_rollback_ci'.chr(96).';';
    if (!is_string($dump) || substr_count($dump, $needle) !== 1) {
        throw new RuntimeException('Unexpected fixture archive.');
    }
    file_put_contents($checkpoint['path'], str_replace($needle, $needle."\n".$pause.";\n", $dump));
    $journal->captured($checkpoint);
    $journal->beforeRestore($checkpoint);
    try {
        $backup->restore($url, $checkpoint);
        $journal->databaseRestored();
        throw new RuntimeException('Fixture should have been interrupted.');
    } catch (Throwable $failure) {
        throw new \SymSvel\Tooling\Update\WorkspaceRecoveryRequired('Fixture restore interrupted.', 0, $failure);
    }
});
PHP;
            $child = new Process([PHP_BINARY, '-r', $script, '--', dirname(__DIR__, 2).'/vendor/autoload.php',
                $backend, $pause], $backend, ['SYMSVEL_INTERRUPTION_FIXTURE_URL'=>$url], timeout: 90);
            $child->start();
            $deadline = microtime(true) + 35;
            do {
                $connectionId = $findPausedConnection();
                if ($connectionId !== null || !$child->isRunning()) {
                    break;
                }
                usleep(100000);
            } while (microtime(true) < $deadline);
            self::assertNotNull($connectionId, 'Native SQL restore did not reach the interruption barrier.');
            self::assertSame('0', $sql("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='symsvel_rollback_ci' AND table_name='".$table."'"));

            $directory = $backend.'/.symsvel/transactions/'.str_repeat('a', 32);
            $journalPath = $directory.'/database-recovery.json';
            $journal = json_decode(file_get_contents($journalPath), true, 16, JSON_THROW_ON_ERROR);
            self::assertSame('restoring', $journal['state']);
            $child->signal(9);
            try {
                $child->wait();
            } catch (ProcessSignaledException) {
                // Expected on an externally terminated process.
            }
            self::assertFalse($child->isRunning());

            // Kill only the uniquely identified SQL connection from this
            // disposable fixture. A descendant can outlive its coordinator.
            $remaining = $findPausedConnection();
            if ($remaining !== null) {
                self::assertSame($connectionId, $remaining);
                $stopPausedConnection($remaining);
            }
            $connectionId = null;
            self::assertSame($journal['transaction'], WorkspaceTransactionLock::interruptedTransaction($backend));
            self::assertSame($journal, json_decode(file_get_contents($journalPath), true, 16, JSON_THROW_ON_ERROR));
            $archive = $directory.'/'.$journal['checkpoint']['file'];
            self::assertSame($journal['checkpoint']['sha256'], hash_file('sha256', $archive));
            try {
                WorkspaceTransactionLock::run($backend, static function (): void {
                    self::fail('Interrupted workspace must not authorize another transaction.');
                });
                self::fail('Interrupted transaction marker was ignored.');
            } catch (WorkspaceTransactionLockException $error) {
                self::assertSame('interrupted', $error->reason);
            }

            $registry = new WorkspaceCleanupRegistry($backend);
            try {
                $registry->enqueue([$directory]);
                self::fail('Unresolved database checkpoint must not be queued for cleanup.');
            } catch (\RuntimeException) {
                self::assertFileExists($archive);
            }
            // Even a stale registry entry must not remove uncertain evidence.
            file_put_contents($backend.'/.symsvel/cleanup-pending.json', json_encode([
                ['id'=>$nonce,'created_at'=>gmdate('c'),'paths'=>[$directory]],
            ], JSON_THROW_ON_ERROR));
            $result = $registry->cleanup();
            self::assertSame(0, $result['removed']);
            self::assertNotEmpty($result['errors']);
            self::assertFileExists($journalPath);
            self::assertFileExists($archive);
        } finally {
            if ($child !== null && $child->isRunning()) {
                $child->stop(0, 9);
            }
            // If an assertion failed before termination, still drain the
            // precisely identified test connection before restoring baseline.
            if ($baseline !== null) {
                $remaining = $findPausedConnection();
                if ($remaining !== null) {
                    $stopPausedConnection($remaining);
                } elseif ($connectionId !== null) {
                    $stopPausedConnection($connectionId);
                }
                $backup->restore($url, $baseline);
                $backup->discard($baseline);
            }
            (new Filesystem())->remove($root);
        }
    }
}
