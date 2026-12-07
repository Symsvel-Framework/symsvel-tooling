<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Update;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use SymSvel\Tooling\Composer\ComposerTransactionRunner;
use SymSvel\Tooling\Update\BackendNativeUpdater;
use SymSvel\Tooling\Update\ComponentUpdater;
use SymSvel\Tooling\Update\WorkspaceTransactionLock;
use SymSvel\Tooling\Update\WorkspaceTransactionLockException;
use SymSvel\Tooling\Update\WorkspaceRecoveryRequired;
use SymSvel\Tooling\Update\WorkspaceTransactionRecoveryCli;

final class WorkspaceTransactionLockTest extends TestCase
{
    private string $root;
    private string $backend;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/symsvel-lock-'.bin2hex(random_bytes(8));
        $this->backend = $this->root.'/first/backend';
        mkdir($this->backend, 0775, true);
        mkdir($this->root.'/second/backend', 0775, true);
        file_put_contents($this->backend.'/composer.json', '{}');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    public function testIndependentProcessesRefuseSameWorkspaceBeforePreparation(): void
    {
        WorkspaceTransactionLock::run($this->backend, function (WorkspaceTransactionLock $held): void {
            $held->assertHeldFor($this->backend);
            foreach (['guard', 'composer', 'global', 'back', 'component', 'install'] as $operation) {
                $child = $this->child($this->backend, $operation);
                self::assertSame(23, $child->run(), $child->getErrorOutput());
                self::assertSame('busy', $child->getOutput());
            }
            self::assertDirectoryDoesNotExist($this->backend.'/.symsvel/transactions');
            $other = $this->child($this->root.'/second/backend', 'guard');
            self::assertSame(0, $other->run(), $other->getErrorOutput());
            self::assertSame('ok', $other->getOutput());
        });
        $next = $this->child($this->backend, 'guard');
        self::assertSame(0, $next->run(), $next->getErrorOutput());
        self::assertSame('', file_get_contents($this->path()));
    }

    public function testNormalFailureReleasesAndExpiredGuardCannotBeReused(): void
    {
        $expired = null;
        try {
            WorkspaceTransactionLock::run($this->backend, static function (WorkspaceTransactionLock $held) use (&$expired): void {
                $expired = $held;
                throw new \LogicException('fixture failure');
            });
            self::fail('Expected operation failure.');
        } catch (\LogicException $error) {
            self::assertSame('fixture failure', $error->getMessage());
        }
        self::assertSame('', file_get_contents($this->path()));
        self::assertNotNull($expired);
        try {
            $expired->assertHeldFor($this->backend);
            self::fail('Expired guard accepted.');
        } catch (WorkspaceTransactionLockException $error) {
            self::assertSame('not_held', $error->reason);
        }
        $next = $this->child($this->backend, 'guard');
        self::assertSame(0, $next->run(), $next->getErrorOutput());
    }

    public function testAbnormalExitLeavesMarkerAndRefusesNewMutation(): void
    {
        $child = $this->child($this->backend, 'interrupt');
        self::assertSame(0, $child->run(), $child->getErrorOutput());
        self::assertMatchesRegularExpression('/^active:[a-f0-9]{32}\\n$/D', (string) file_get_contents($this->path()));
        $next = $this->child($this->backend, 'composer');
        self::assertSame(23, $next->run(), $next->getErrorOutput());
        self::assertSame('interrupted', $next->getOutput());
        self::assertDirectoryDoesNotExist($this->backend.'/.symsvel/transactions');
        self::assertMatchesRegularExpression('/^active:[a-f0-9]{32}\\n$/D', (string) file_get_contents($this->path()));
    }

    public function testIncompleteRecoveryKeepsMarkerEvenAfterNormalUnwind(): void
    {
        try {
            WorkspaceTransactionLock::run($this->backend, static function (): void {
                throw new WorkspaceRecoveryRequired('fixture incomplete recovery');
            });
            self::fail('Expected incomplete recovery.');
        } catch (WorkspaceRecoveryRequired $error) {
            self::assertSame('fixture incomplete recovery', $error->getMessage());
        }
        self::assertMatchesRegularExpression('/^active:[a-f0-9]{32}\\n$/D', (string) file_get_contents($this->path()));
        $next = $this->child($this->backend, 'install');
        self::assertSame(23, $next->run(), $next->getErrorOutput());
        self::assertSame('interrupted', $next->getOutput());
    }

    public function testAcknowledgementRequiresExactIdentityAndPreservesCheckpoints(): void
    {
        self::assertNull(WorkspaceTransactionLock::interruptedTransaction($this->backend));
        self::assertFileDoesNotExist($this->path());
        $child = $this->child($this->backend, 'interrupt');
        self::assertSame(0, $child->run(), $child->getErrorOutput());
        $id = WorkspaceTransactionLock::interruptedTransaction($this->backend);
        self::assertNotNull($id);
        $marker = file_get_contents($this->path());
        $checkpoint = $this->backend.'/.symsvel/transactions/'.str_repeat('a', 32);
        mkdir($checkpoint, 0775, true);
        file_put_contents($checkpoint.'/evidence', 'preserve');
        foreach ([
            [$id, false, true, 'verification_required'],
            [$id, true, false, 'verification_required'],
            [str_repeat($id[0] === 'a' ? 'b' : 'a', 32), true, true, 'identity_mismatch'],
        ] as [$candidate, $stopped, $verified, $reason]) {
            try {
                WorkspaceTransactionLock::acknowledge($this->backend, $candidate, $stopped, $verified);
                self::fail('Unverified acknowledgement accepted.');
            } catch (WorkspaceTransactionLockException $error) {
                self::assertSame($reason, $error->reason);
            }
            self::assertSame($marker, file_get_contents($this->path()));
        }
        $journal = dirname($this->path()).'/migration-recovery.json';
        file_put_contents($journal, '{}');
        try {
            WorkspaceTransactionLock::acknowledge($this->backend, $id, true, true);
            self::fail('Pending migration recovery ignored.');
        } catch (WorkspaceTransactionLockException $error) {
            self::assertSame('pending_recovery', $error->reason);
        }
        unlink($journal);

        $cli = new WorkspaceTransactionRecoveryCli();
        $messages = [];
        $emit = static function (string $message) use (&$messages): void { $messages[] = $message; };
        self::assertSame(1, $cli->run($this->backend, 'recovery:status', [], $emit, $emit));
        self::assertStringContainsString($id, end($messages));
        self::assertSame(2, $cli->run($this->backend, 'recovery:finalize', ['--transaction='.$id, '--writers-stopped'], $emit, $emit));
        self::assertSame($marker, file_get_contents($this->path()));
        self::assertSame(0, $cli->run($this->backend, 'recovery:finalize', ['--transaction='.$id, '--writers-stopped', '--verified-workspace'], $emit, $emit));
        self::assertFileExists($this->path());
        self::assertSame('', file_get_contents($this->path()));
        self::assertSame('preserve', file_get_contents($checkpoint.'/evidence'));
        self::assertSame(0, $cli->run($this->backend, 'recovery:status', [], $emit, $emit));

        $child = $this->child($this->backend, 'interrupt');
        self::assertSame(0, $child->run(), $child->getErrorOutput());
        self::assertNotSame($id, WorkspaceTransactionLock::interruptedTransaction($this->backend));
        self::assertSame(1, $cli->run($this->backend, 'recovery:finalize', ['--transaction='.$id, '--writers-stopped', '--verified-workspace'], $emit, $emit));
    }

    public function testRecoveryStatusReportsDatabaseEvidenceAndRequiresIndependentConfirmation(): void
    {
        $child = $this->child($this->backend, 'interrupt');
        self::assertSame(0, $child->run(), $child->getErrorOutput());
        $id = WorkspaceTransactionLock::interruptedTransaction($this->backend);
        $directory = $this->backend.'/.symsvel/transactions/'.str_repeat('c', 32);
        mkdir($directory, 0700, true);
        $journal = new \SymSvel\Tooling\Update\WorkspaceDatabaseRecoveryJournal($directory, $id, ['driver'=>'pdo_sqlite','path'=>'/fixture.sqlite']);
        $archive = $directory.'/.database-test';
        file_put_contents($archive, 'fixture dump');
        $checkpoint = ['driver'=>'sqlite','path'=>$archive];
        $journal->captured($checkpoint);
        $journal->beforeRestore($checkpoint);
        $status = WorkspaceTransactionLock::recoveryStatus($this->backend);
        self::assertSame($id, $status['id']);
        self::assertSame([['directory'=>str_repeat('c', 32),'state'=>'restoring','archive'=>'archive_verified']], $status['evidence']);
        $messages = [];
        $emit = static function (string $message) use (&$messages): void { $messages[] = $message; };
        $cli = new WorkspaceTransactionRecoveryCli();
        self::assertSame(1, $cli->run($this->backend, 'recovery:status', [], $emit, $emit));
        self::assertStringContainsString(str_repeat('c', 32), implode("\n", $messages));
        self::assertStringContainsString('--verified-database', implode("\n", $messages));
        $arguments = ['--transaction='.$id, '--writers-stopped', '--verified-workspace'];
        self::assertSame(1, $cli->run($this->backend, 'recovery:finalize', $arguments, $emit, $emit));
        self::assertSame($id, WorkspaceTransactionLock::interruptedTransaction($this->backend));
        file_put_contents($archive, 'altered');
        self::assertSame('archive_unavailable', WorkspaceTransactionLock::recoveryStatus($this->backend)['evidence'][0]['archive']);
        // An operator may have manually restored an independent backup.
        $evidence = file_get_contents($directory.'/database-recovery.json');
        self::assertSame(0, $cli->run($this->backend, 'recovery:finalize', [...$arguments, '--verified-database'], $emit, $emit));
        self::assertSame($evidence, file_get_contents($directory.'/database-recovery.json'));
        self::assertSame('altered', file_get_contents($archive));
        self::assertNull(WorkspaceTransactionLock::recoveryStatus($this->backend));
    }

    public function testMalformedDatabaseEvidencePreventsAcknowledgement(): void
    {
        $child = $this->child($this->backend, 'interrupt');
        self::assertSame(0, $child->run(), $child->getErrorOutput());
        $id = WorkspaceTransactionLock::interruptedTransaction($this->backend);
        $directory = $this->backend.'/.symsvel/transactions/'.str_repeat('d', 32);
        mkdir($directory, 0700, true);
        file_put_contents($directory.'/database-recovery.json', '{');
        try {
            WorkspaceTransactionLock::acknowledge($this->backend, $id, true, true, true);
            self::fail('Malformed recovery evidence ignored.');
        } catch (WorkspaceTransactionLockException $error) {
            self::assertSame('invalid_recovery_evidence', $error->reason);
        }
        self::assertSame($id, WorkspaceTransactionLock::interruptedTransaction($this->backend));
        self::assertSame('{', file_get_contents($directory.'/database-recovery.json'));
    }

    public function testAcknowledgementCannotClearActiveGuard(): void
    {
        WorkspaceTransactionLock::run($this->backend, function (): void {
            $child = $this->child($this->backend, 'acknowledge');
            self::assertSame(23, $child->run(), $child->getErrorOutput());
            self::assertSame('busy', $child->getOutput());
        });
    }

    public function testMalformedMarkerFailsClosed(): void
    {
        mkdir(dirname($this->path()));
        file_put_contents($this->path(), 'corrupted');
        $child = $this->child($this->backend, 'guard');
        self::assertSame(23, $child->run(), $child->getErrorOutput());
        self::assertSame('invalid_marker', $child->getOutput());
        self::assertSame('corrupted', file_get_contents($this->path()));
    }

    public function testGuardCannotAuthorizeAnotherWorkspace(): void
    {
        WorkspaceTransactionLock::run($this->backend, function (WorkspaceTransactionLock $held): void {
            try {
                $held->assertHeldFor($this->root.'/second/backend');
                self::fail('Wrong workspace authorized.');
            } catch (WorkspaceTransactionLockException $error) {
                self::assertSame('not_held', $error->reason);
            }
        });
    }

    public function testRefusesLinkedLockWithoutTouchingTarget(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('POSIX link fixture.');
        }
        mkdir(dirname($this->path()));
        $outside = $this->root.'/sentinel';
        file_put_contents($outside, 'untouched');
        foreach (['symlink', 'link'] as $link) {
            self::assertTrue($link($outside, $this->path()));
            $child = $this->child($this->backend, 'guard');
            self::assertSame(23, $child->run(), $child->getErrorOutput());
            self::assertSame('unsafe', $child->getOutput());
            self::assertSame('untouched', file_get_contents($outside));
            unlink($this->path());
        }
    }

    public function testCataloguesAreCompleteAndEnglishIsFallback(): void
    {
        $directory = dirname(__DIR__, 2).'/translations/';
        $en = require $directory.'workspace_transaction.en.php';
        $fr = require $directory.'workspace_transaction.fr.php';
        self::assertSame(array_keys($en), array_keys($fr));
        foreach ($en as $key => $message) {
            self::assertNotSame('', $message);
            self::assertNotSame('', $fr[$key]);
            self::assertSame($message, WorkspaceTransactionLock::message($key, 'de'));
            self::assertSame($fr[$key], WorkspaceTransactionLock::message($key, 'fr_FR'));
        }
    }

    private function path(): string
    {
        return dirname($this->backend).'/.symsvel/development-transaction.lock';
    }

    private function child(string $backend, string $operation): Process
    {
        $script = <<<'PHP'
require $argv[1];
$backend = $argv[2];
try {
    switch ($argv[3]) {
        case 'composer':
            (new \SymSvel\Tooling\Composer\ComposerTransactionRunner())->run($backend, ['update']);
            break;
        case 'global':
            (new \SymSvel\Tooling\Update\BackendNativeUpdater())->updateWorkspace($backend);
            break;
        case 'back':
            (new \SymSvel\Tooling\Update\BackendNativeUpdater())->update($backend);
            break;
        case 'component':
            (new \SymSvel\Tooling\Update\ComponentUpdater())->update($backend, 'bo');
            break;
        case 'install':
            (new \SymSvel\Tooling\Installation\ComponentLifecycleInstaller())->install($backend, 'app');
            break;
        case 'acknowledge':
            \SymSvel\Tooling\Update\WorkspaceTransactionLock::acknowledge($backend, str_repeat('a', 32), true, true);
            break;
        case 'interrupt':
            \SymSvel\Tooling\Update\WorkspaceTransactionLock::run($backend, static function (): void { exit(0); });
            break;
        default:
            \SymSvel\Tooling\Update\WorkspaceTransactionLock::run($backend, static function (): void {});
    }
    echo 'ok';
} catch (\SymSvel\Tooling\Update\WorkspaceTransactionLockException $error) {
    echo $error->reason;
    exit(23);
}
PHP;
        return new Process([PHP_BINARY, '-r', $script, '--', dirname(__DIR__, 2).'/vendor/autoload.php', $backend, $operation], timeout: 15);
    }
}
