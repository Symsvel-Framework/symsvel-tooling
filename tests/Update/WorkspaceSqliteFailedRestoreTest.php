<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Update;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use SymSvel\Tooling\Composer\ComposerTransactionRunner;
use SymSvel\Tooling\Update\WorkspaceCleanupRegistry;
use SymSvel\Tooling\Update\WorkspaceRecoveryRequired;
use SymSvel\Tooling\Update\WorkspaceTransactionLock;
use SymSvel\Tooling\Update\WorkspaceTransactionLockException;

/** Real sqlite3 restore refusal while a competing writer owns the database. */
final class WorkspaceSqliteFailedRestoreTest extends TestCase
{
    public function testLockedSqliteRestoreCannotCertifyRollbackOrDiscardEvidence(): void
    {
        $probe = new Process(['sqlite3', '-version']);
        $probe->run();
        if (!$probe->isSuccessful() || !in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('Native SQLite CLI and PDO required.');
        }

        $root = sys_get_temp_dir().'/symsvel-sqlite-restore-failure-'.bin2hex(random_bytes(8));
        $backend = $root.'/backend';
        mkdir($backend.'/vendor/composer', 0700, true);
        file_put_contents($backend.'/composer.json', '{"require":{"existing":"1.0"}}');
        file_put_contents($backend.'/composer.lock', '{"packages":[{"name":"existing"}]}');
        file_put_contents($backend.'/vendor/composer/installed.json', '{"packages":[]}');
        $database = $backend.'/fixture.sqlite';
        $db = new \PDO('sqlite:'.$database);
        $db->exec("PRAGMA journal_mode=DELETE; CREATE TABLE fixture (value TEXT); INSERT INTO fixture VALUES ('before');");
        file_put_contents($backend.'/.env.local', 'DATABASE_URL="sqlite:///%kernel.project_dir%/fixture.sqlite"'."\n");

        $writerLocked = false;
        try {
            $runner = new ComposerTransactionRunner(commandRunner: static function () use ($db, &$writerLocked, $backend): void {
                $db->exec("UPDATE fixture SET value='after'");
                file_put_contents($backend.'/composer.lock', '{"mutated":true}');
                $db->exec('BEGIN EXCLUSIVE');
                $writerLocked = true;
                throw new \RuntimeException('Late fixture failure while another writer owns SQLite.');
            });
            try {
                $runner->run($backend, ['update', 'existing']);
                self::fail('Locked database restoration was incorrectly certified.');
            } catch (WorkspaceRecoveryRequired $error) {
                self::assertStringContainsString('incomplete recovery', $error->getMessage());
            }
            self::assertTrue($writerLocked);
            $db->exec('ROLLBACK');
            $writerLocked = false;
            self::assertSame('after', $db->query('SELECT value FROM fixture')->fetchColumn());
            self::assertSame('ok', $db->query('PRAGMA integrity_check')->fetchColumn());
            self::assertSame('{"packages":[{"name":"existing"}]}', file_get_contents($backend.'/composer.lock'));

            $paths = glob($backend.'/.symsvel/transactions/*/database-recovery.json');
            self::assertCount(1, $paths);
            $journal = json_decode(file_get_contents($paths[0]), true, 16, JSON_THROW_ON_ERROR);
            self::assertSame('restoring', $journal['state']);
            $directory = dirname($paths[0]);
            $archive = $directory.'/'.$journal['checkpoint']['file'];
            self::assertSame($journal['checkpoint']['sha256'], hash_file('sha256', $archive));
            self::assertSame($journal['transaction'], WorkspaceTransactionLock::interruptedTransaction($backend));
            $saved = new \PDO('sqlite:'.$archive);
            self::assertSame('before', $saved->query('SELECT value FROM fixture')->fetchColumn());
            $saved = null;
            try {
                WorkspaceTransactionLock::run($backend, static function (): void {
                    self::fail('Unresolved SQLite transaction authorized mutation.');
                });
                self::fail('Interrupted marker ignored.');
            } catch (WorkspaceTransactionLockException $error) {
                self::assertSame('interrupted', $error->reason);
            }
            try {
                (new WorkspaceCleanupRegistry($backend))->enqueue([$directory]);
                self::fail('Unresolved SQLite checkpoint authorized cleanup.');
            } catch (\RuntimeException) {
                self::assertFileExists($archive);
            }
        } finally {
            if ($writerLocked) {
                $db->exec('ROLLBACK');
            }
            $db = null;
            (new Filesystem())->remove($root);
        }
    }
}
