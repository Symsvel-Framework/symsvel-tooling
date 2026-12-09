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

/** Native pg_restore interruption on the disposable local CI database only. */
final class WorkspacePostgresInterruptedRestoreTest extends TestCase
{
    public function testPostgresRestoreInterruptedDuringCopyRetainsEvidence(): void
    {
        $url = getenv('SYMSVEL_TEST_POSTGRES_URL');
        if (PHP_OS_FAMILY !== 'Linux' || !is_string($url) || $url === '') {
            self::markTestSkipped('Dedicated Linux PostgreSQL interruption database not configured.');
        }
        $parts = parse_url($url);
        if ($parts === false || ($parts['scheme'] ?? null) !== 'postgresql'
            || ($parts['host'] ?? null) !== '127.0.0.1' || (int) ($parts['port'] ?? 0) !== 5432
            || ($parts['path'] ?? null) !== '/symsvel_rollback_ci') {
            self::fail('Interruption test requires dedicated local PostgreSQL CI database.');
        }

        $root = sys_get_temp_dir().'/symsvel-pg-interruption-'.bin2hex(random_bytes(8));
        $backend = $root.'/backend';
        mkdir($backend, 0700, true);
        mkdir($root.'/baseline');
        $nonce = bin2hex(random_bytes(6));
        $application = 'symsvel_restore_'.$nonce;
        $table = 'symsvel_interrupt_'.$nonce;
        $function = 'symsvel_pause_'.$nonce;
        $args = ['psql', '-X', '-w', '-At', '-v', 'ON_ERROR_STOP=1',
            '--host=127.0.0.1', '--port=5432', '--username='.rawurldecode((string) $parts['user'])];
        $env = WorkspaceSqlClientRouting::postgresEnvironment(rawurldecode((string) ($parts['pass'] ?? '')));
        $sql = static function (string $query, string $database = 'postgres') use ($args, $env): string {
            $process = new Process([...$args, '--dbname='.$database, '--command='.$query], null, $env, timeout: 10);
            $process->mustRun();
            return trim($process->getOutput());
        };
        $findPausedConnection = static function () use ($sql, $application): ?int {
            $value = $sql("SELECT pid FROM pg_stat_activity WHERE datname='symsvel_rollback_ci' AND application_name='".$application."' AND wait_event='PgSleep'");
            return preg_match('/^[0-9]+$/D', $value) ? (int) $value : null;
        };
        $drain = static function () use ($sql, $application): void {
            // Terminate only sessions belonging to this unique test restore.
            $sql("SELECT pg_terminate_backend(pid, 5000) FROM pg_stat_activity WHERE application_name='".$application."' AND pid <> pg_backend_pid()");
            $deadline = microtime(true) + 10;
            do {
                if ($sql("SELECT count(*) FROM pg_stat_activity WHERE application_name='".$application."'") === '0') {
                    return;
                }
                usleep(100000);
            } while (microtime(true) < $deadline);
            throw new \RuntimeException('Fixture PostgreSQL connections did not terminate.');
        };

        $backup = new WorkspaceDatabaseBackup(strictDevelopmentRouting: true);
        $baseline = null;
        $child = null;
        try {
            $baseline = $backup->capture($root.'/baseline', $url);
            // PostgreSQL evaluates CHECK during COPY. Pause only the uniquely
            // named restore connection, not normal fixture insert or pg_dump.
            $body = 'BEGIN IF current_setting('."'application_name'".') = '."'".$application."'".' THEN PERFORM pg_sleep(60); END IF; RETURN true; END;';
            $sql('CREATE FUNCTION public.'.$function.'(integer) RETURNS boolean LANGUAGE plpgsql AS $$'.$body.'$$; '
                .'CREATE TABLE public.'.$table.' (id integer PRIMARY KEY CHECK (public.'.$function.'(id))); '
                .'INSERT INTO public.'.$table.' VALUES (1);', 'symsvel_rollback_ci');
            $oldOid = $sql("SELECT oid FROM pg_database WHERE datname='symsvel_rollback_ci'");
            $script = <<<'PHP'
require $argv[1];
$backend = $argv[2];
$url = getenv('SYMSVEL_INTERRUPTION_FIXTURE_URL');
\SymSvel\Tooling\Update\WorkspaceTransactionLock::run($backend, static function ($lock) use ($backend, $url): void {
    $directory = $backend.'/.symsvel/transactions/'.str_repeat('a', 32);
    mkdir($directory, 0700, true);
    $backup = new \SymSvel\Tooling\Update\WorkspaceDatabaseBackup(strictDevelopmentRouting: true);
    $journal = new \SymSvel\Tooling\Update\WorkspaceDatabaseRecoveryJournal(
        $directory, $lock->transactionId($backend), ['driver'=>'pdo_pgsql','dbname'=>'symsvel_rollback_ci']);
    $checkpoint = $backup->capture($backend, $url, transactionDirectory: $directory);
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
            $child = new Process([PHP_BINARY, '-r', $script, '--', dirname(__DIR__, 2).'/vendor/autoload.php', $backend],
                $backend, ['SYMSVEL_INTERRUPTION_FIXTURE_URL'=>$url, 'PGAPPNAME'=>$application], timeout: 90);
            $child->start();
            $deadline = microtime(true) + 35;
            do {
                $pid = $findPausedConnection();
                if ($pid !== null || !$child->isRunning()) {
                    break;
                }
                usleep(100000);
            } while (microtime(true) < $deadline);
            self::assertNotNull($pid, 'pg_restore did not reach the COPY interruption barrier.');
            $newOid = $sql("SELECT oid FROM pg_database WHERE datname='symsvel_rollback_ci'");
            self::assertNotSame('', $newOid);
            self::assertNotSame($oldOid, $newOid, 'Native restore must have recreated the database.');

            $directory = $backend.'/.symsvel/transactions/'.str_repeat('a', 32);
            $journalPath = $directory.'/database-recovery.json';
            $journal = json_decode(file_get_contents($journalPath), true, 16, JSON_THROW_ON_ERROR);
            self::assertSame('restoring', $journal['state']);
            $child->signal(9);
            try {
                $child->wait();
            } catch (ProcessSignaledException) {
                // Expected on externally terminated coordinator.
            }
            self::assertFalse($child->isRunning());
            $drain();
            self::assertSame($journal['transaction'], WorkspaceTransactionLock::interruptedTransaction($backend));
            self::assertSame($journal, json_decode(file_get_contents($journalPath), true, 16, JSON_THROW_ON_ERROR));
            $archive = $directory.'/'.$journal['checkpoint']['file'];
            self::assertSame($journal['checkpoint']['sha256'], hash_file('sha256', $archive));
            self::assertSame('0', $sql('SELECT count(*) FROM public.'.$table, 'symsvel_rollback_ci'));
            try {
                WorkspaceTransactionLock::run($backend, static function (): void {
                    self::fail('Interrupted workspace must not authorize another transaction.');
                });
                self::fail('Interrupted marker ignored.');
            } catch (WorkspaceTransactionLockException $error) {
                self::assertSame('interrupted', $error->reason);
            }
            try {
                (new WorkspaceCleanupRegistry($backend))->enqueue([$directory]);
                self::fail('Unresolved database checkpoint authorized for cleanup.');
            } catch (\RuntimeException) {
                self::assertFileExists($archive);
            }
        } finally {
            if ($child !== null && $child->isRunning()) {
                $child->stop(0, 9);
            }
            if ($baseline !== null) {
                $drain();
                $backup->restore($url, $baseline);
                $backup->discard($baseline);
            }
            (new Filesystem())->remove($root);
        }
    }
}
