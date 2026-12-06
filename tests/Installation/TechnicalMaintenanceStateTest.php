<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Installation;

use PHPUnit\Framework\TestCase;
use SymSvel\Tooling\Installation\TechnicalMaintenanceState;
use Symfony\Component\Process\Process;

final class TechnicalMaintenanceStateTest extends TestCase
{
    private string $root;
    private string $directory;
    private string $marker;
    private const REVISION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const OTHER = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/symsvel-maintenance-state-'.bin2hex(random_bytes(8));
        $this->directory = $this->root.'/.symsvel';
        $this->marker = $this->directory.'/maintenance.json';
        mkdir($this->directory, 0777, true);
        file_put_contents($this->directory.'/setup.json', '{"schema":1,"status":"completed"}');
        touch($this->directory.'/maintenance-requests.lock');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
        rmdir($this->root);
    }

    public function testSameRevisionResumesAndOnlySuccessfulVerificationReleases(): void
    {
        $state = new TechnicalMaintenanceState();
        $state->enter($this->root, self::REVISION);
        $original = file_get_contents($this->marker);
        self::assertSame(['schema' => 1, 'revision' => self::REVISION], json_decode($original, true, 8, JSON_THROW_ON_ERROR));
        $state->enter($this->root, self::REVISION);
        self::assertSame($original, file_get_contents($this->marker));

        try {
            $state->deliver($this->root, self::REVISION, static fn (): bool => false);
            self::fail('Failed verification must retain maintenance.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('verification failed', $exception->getMessage());
        }
        self::assertSame($original, file_get_contents($this->marker));
        $state->deliver($this->root, self::REVISION, function (): bool {
            self::assertFileExists($this->marker);
            return true;
        });
        self::assertFileDoesNotExist($this->marker);
        self::assertFileExists($this->directory.'/maintenance-state.lock');
    }

    public function testAnotherRevisionCannotEnterOrClearExistingMaintenance(): void
    {
        $state = new TechnicalMaintenanceState();
        $state->enter($this->root, self::REVISION);
        try {
            $state->enter($this->root, self::OTHER);
            self::fail('Different revision must be refused.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('interrupted maintenance revision', $exception->getMessage());
        }
        try {
            $state->deliver($this->root, self::OTHER, static function (): bool {
                self::fail('Verification must not run for another revision.');
            });
            self::fail('Different revision must not clear maintenance.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('interrupted maintenance revision', $exception->getMessage());
        }
        self::assertSame(self::REVISION, json_decode(file_get_contents($this->marker), true)['revision']);
    }

    public function testRecoveryJournalPreventsReleaseEvenWhenCreatedDuringVerification(): void
    {
        $state = new TechnicalMaintenanceState();
        $state->enter($this->root, self::REVISION);
        $journal = $this->directory.'/module-removal-recovery.json';
        try {
            $state->deliver($this->root, self::REVISION, static function () use ($journal): bool {
                file_put_contents($journal, '{}');
                return true;
            });
            self::fail('Pending recovery must prevent release.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('Unresolved production recovery', $exception->getMessage());
        }
        self::assertFileExists($this->marker);
        $this->expectException(\RuntimeException::class);
        $state->deliver($this->root, self::REVISION, static function (): bool {
            self::fail('Verification must not run with a pending journal.');
        });
    }

    public function testVerificationExceptionLeavesMarkerUntouched(): void
    {
        $state = new TechnicalMaintenanceState();
        $state->enter($this->root, self::REVISION);
        try {
            $state->deliver($this->root, self::REVISION, static function (): bool {
                throw new \LogicException('interrupted');
            });
            self::fail('Expected interruption.');
        } catch (\LogicException $exception) {
            self::assertSame('interrupted', $exception->getMessage());
        }
        self::assertFileExists($this->marker);
    }

    public function testConcurrentWriterIsRefusedWithoutReleasingItsLock(): void
    {
        $path = $this->directory.'/maintenance-state.lock';
        $process = new Process([PHP_BINARY, '-r', 'require $argv[1]; require $argv[2]; try { (new \SymSvel\Tooling\Installation\TechnicalMaintenanceState())->enter($argv[3], $argv[4]); exit(2); } catch (\RuntimeException $e) { echo $e->getMessage(); exit(0); }',
            dirname(__DIR__, 2).'/src/Installation/SetupState.php',
            dirname(__DIR__, 2).'/src/Installation/TechnicalMaintenanceState.php',
            $this->root, self::REVISION,
        ]);
        $lock = fopen($path, 'c+b');
        self::assertIsResource($lock);
        try {
            self::assertTrue(flock($lock, LOCK_EX | LOCK_NB));
            $process->mustRun();
            self::assertStringContainsString('Another maintenance state transition is running', $process->getOutput());
            self::assertFileDoesNotExist($this->marker);
        } finally {
            fclose($lock);
        }
        (new TechnicalMaintenanceState())->enter($this->root, self::REVISION);
        self::assertFileExists($this->marker);
    }

    public function testMissingNativeRequestLockCannotStartDelivery(): void
    {
        unlink($this->directory.'/maintenance-requests.lock');
        try {
            (new TechnicalMaintenanceState())->deliver($this->root, self::REVISION, static function (): bool {
                self::fail('Delivery must not run without an installed request lock.');
            }, 0);
            self::fail('Missing native request lock must be refused.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('missing or unsafe', $exception->getMessage());
        }
        self::assertFileExists($this->marker);
    }

    public function testActiveRequestTimesOutThenSameRevisionCanResume(): void
    {
        $lockPath = $this->directory.'/maintenance-requests.lock';
        $lock = fopen($lockPath, 'rb');
        self::assertIsResource($lock);
        $process = new Process([PHP_BINARY, '-r', 'require $argv[1]; require $argv[2]; try { (new \SymSvel\Tooling\Installation\TechnicalMaintenanceState())->deliver($argv[3], $argv[4], static function (): bool { exit(3); }, 0); exit(2); } catch (\RuntimeException $e) { echo $e->getMessage(); exit(0); }',
            dirname(__DIR__, 2).'/src/Installation/SetupState.php',
            dirname(__DIR__, 2).'/src/Installation/TechnicalMaintenanceState.php',
            $this->root, self::REVISION,
        ]);
        try {
            self::assertTrue(flock($lock, LOCK_SH | LOCK_NB));
            $process->mustRun();
            self::assertStringContainsString('Request drain timed out', $process->getOutput());
            self::assertFileExists($this->marker);
        } finally {
            fclose($lock);
        }
        (new TechnicalMaintenanceState())->deliver($this->root, self::REVISION, function () use ($lockPath): bool {
            self::assertFileExists($this->marker);
            $probe = new Process([PHP_BINARY, '-r', '$f=fopen($argv[1], "rb"); exit(flock($f, LOCK_SH|LOCK_NB) ? 1 : 0);', $lockPath]);
            $probe->mustRun();
            return true;
        }, 0);
        self::assertFileDoesNotExist($this->marker);
        self::assertFileExists($lockPath);
    }

    public function testProductionJournalMayBeResumedButMustBeClearedBeforeRelease(): void
    {
        $state = new TechnicalMaintenanceState();
        $state->enter($this->root, self::REVISION);
        $journal = $this->directory.'/production-migrations.json';
        file_put_contents($journal, '{}');
        try {
            $state->deliver($this->root, self::REVISION, static fn (): bool => true, 0);
            self::fail('Incomplete production journal must retain maintenance.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('Unresolved production recovery', $exception->getMessage());
        }
        self::assertFileExists($this->marker);
        $state->deliver($this->root, self::REVISION, static function () use ($journal): bool {
            return unlink($journal);
        }, 0);
        self::assertFileDoesNotExist($this->marker);
    }

    public function testMalformedMarkerIsNeverOverwritten(): void
    {
        file_put_contents($this->marker, '{broken');
        try {
            (new TechnicalMaintenanceState())->enter($this->root, self::REVISION);
            self::fail('Invalid state must be refused.');
        } catch (\JsonException) {
            self::assertSame('{broken', file_get_contents($this->marker));
        }
    }

    public function testIncompleteSetupCannotEnterMaintenance(): void
    {
        file_put_contents($this->directory.'/setup.json', '{"schema":1,"status":"pending"}');
        try {
            (new TechnicalMaintenanceState())->enter($this->root, self::REVISION);
            self::fail('Incomplete Setup must be refused.');
        } catch (\DomainException) {
            self::assertFileDoesNotExist($this->marker);
        }
    }

    public function testOfflineOperationErrorCatalogueParity(): void
    {
        $expected = [
            'documents.recovery.absence_not_confirmed',
            'documents.recovery.baseline_unavailable',
            'documents.recovery.delivery_active',
            'documents.recovery.delivery_state_unavailable',
            'documents.recovery.invalid_action',
            'documents.recovery.invalid_timeout',
            'documents.recovery.module_unavailable',
            'documents.recovery.request_drain_timeout',
            'documents.recovery.request_lock_unreadable',
            'documents.recovery.request_lock_unsafe',
            'documents.recovery.transition_busy',
            'documents.recovery.transition_lock_unreadable',
            'documents.recovery.transition_lock_unsafe',
            'documents.recovery.volume_not_confirmed',
            'documents.recovery.volume_unavailable',
            'documents.recovery.writers_not_confirmed',
        ];
        foreach (['en', 'fr'] as $locale) {
            $source = (string) file_get_contents(dirname(__DIR__, 2).'/translations/documents_recovery.'.$locale.'.yaml');
            preg_match_all("/^(documents\\.recovery\\.[a-z_]+): '[^'\\r\\n]+'\\r?$/m", $source, $matches);
            $keys = $matches[1];
            sort($keys);
            self::assertSame($expected, $keys);
        }
    }

    public function testOfflineOperationRequiresExplicitConfirmationAndNeverCreatesMarker(): void
    {
        $state = new TechnicalMaintenanceState();
        try {
            $state->withQuiescedRequests($this->root, false, static function (): void {
                self::fail('Unconfirmed operation must not run.');
            }, 0);
            self::fail('Expected explicit confirmation requirement.');
        } catch (\DomainException $exception) {
            self::assertSame('documents.recovery.writers_not_confirmed', $exception->getMessage());
        }
        self::assertFileDoesNotExist($this->marker);
        $called = false;
        $state->withQuiescedRequests($this->root, true, function () use (&$called): void {
            $called = true;
            self::assertFileDoesNotExist($this->marker);
            $probe = new Process([PHP_BINARY, '-r', '$f=fopen($argv[1], "rb"); exit(flock($f, LOCK_SH|LOCK_NB) ? 1 : 0);', $this->directory.'/maintenance-requests.lock']);
            $probe->mustRun();
            $transition = new Process([PHP_BINARY, '-r', 'require $argv[1]; require $argv[2]; try { (new \SymSvel\Tooling\Installation\TechnicalMaintenanceState())->enter($argv[3], $argv[4]); exit(2); } catch (\RuntimeException $e) { echo $e->getMessage(); exit(0); }',
                dirname(__DIR__, 2).'/src/Installation/SetupState.php',
                dirname(__DIR__, 2).'/src/Installation/TechnicalMaintenanceState.php',
                $this->root, self::REVISION,
            ]);
            $transition->mustRun();
            self::assertStringContainsString('Another maintenance state transition is running', $transition->getOutput());
            self::assertFileDoesNotExist($this->marker);
        }, 0);
        self::assertTrue($called);
        self::assertFileDoesNotExist($this->marker);
        self::assertFileExists($this->directory.'/maintenance-requests.lock');
        self::assertFileExists($this->directory.'/maintenance-state.lock');
        $probe = new Process([PHP_BINARY, '-r', '$f=fopen($argv[1], "rb"); exit(flock($f, LOCK_SH|LOCK_NB) ? 0 : 1);', $this->directory.'/maintenance-requests.lock']);
        $probe->mustRun();
    }

    public function testOfflineOperationNeverBorrowsExistingDeliveryMarker(): void
    {
        $state = new TechnicalMaintenanceState();
        $state->enter($this->root, self::REVISION);
        $before = file_get_contents($this->marker);
        try {
            $state->withQuiescedRequests($this->root, true, static function (): void {
                self::fail('Delivery marker must block offline operations.');
            }, 0);
            self::fail('Expected delivery conflict.');
        } catch (\DomainException $exception) {
            self::assertSame('documents.recovery.delivery_active', $exception->getMessage());
        }
        self::assertSame($before, file_get_contents($this->marker));
    }

    public function testOfflineOperationRefusesActiveRequestsAndReleasesLocksAfterFailure(): void
    {
        $state = new TechnicalMaintenanceState();
        $lockPath = $this->directory.'/maintenance-requests.lock';
        $lock = fopen($lockPath, 'rb');
        self::assertIsResource($lock);
        try {
            self::assertTrue(flock($lock, LOCK_SH | LOCK_NB));
            $process = new Process([PHP_BINARY, '-r', 'require $argv[1]; require $argv[2]; try { (new \SymSvel\Tooling\Installation\TechnicalMaintenanceState())->withQuiescedRequests($argv[3], true, static function (): void { exit(3); }, 0); exit(2); } catch (\RuntimeException $e) { echo $e->getMessage(); exit(0); }',
                dirname(__DIR__, 2).'/src/Installation/SetupState.php',
                dirname(__DIR__, 2).'/src/Installation/TechnicalMaintenanceState.php',
                $this->root,
            ]);
            $process->mustRun();
            self::assertSame('documents.recovery.request_drain_timeout', $process->getOutput());
            self::assertFileDoesNotExist($this->marker);
        } finally {
            fclose($lock);
        }

        try {
            $state->withQuiescedRequests($this->root, true, static function (): void {
                throw new \LogicException('interrupted operation');
            }, 0);
            self::fail('Expected operation failure.');
        } catch (\LogicException $exception) {
            self::assertSame('interrupted operation', $exception->getMessage());
        }
        self::assertFileDoesNotExist($this->marker);
        $state->enter($this->root, self::REVISION);
        $state->deliver($this->root, self::REVISION, static fn (): bool => true, 0);
        self::assertFileDoesNotExist($this->marker);
    }

    public function testOfflineOperationRefusesPendingProductionRecovery(): void
    {
        $journal = $this->directory.'/production-migrations.json';
        file_put_contents($journal, '{}');
        try {
            (new TechnicalMaintenanceState())->withQuiescedRequests($this->root, true, static function (): void {
                self::fail('Pending migration journal must block offline operations.');
            }, 0);
            self::fail('Expected production recovery refusal.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('Unresolved production recovery', $exception->getMessage());
        }
        self::assertSame('{}', file_get_contents($journal));
        self::assertFileDoesNotExist($this->marker);
    }

    public function testOfflineOperationRefusesMissingRequestLock(): void
    {
        unlink($this->directory.'/maintenance-requests.lock');
        try {
            (new TechnicalMaintenanceState())->withQuiescedRequests($this->root, true, static function (): void {
                self::fail('Missing native lock must block operation.');
            }, 0);
            self::fail('Expected missing lock refusal.');
        } catch (\RuntimeException $exception) {
            self::assertSame('documents.recovery.request_lock_unsafe', $exception->getMessage());
        }
        self::assertFileDoesNotExist($this->marker);
        self::assertFileDoesNotExist($this->directory.'/maintenance-requests.lock');
    }

    public function testOfflineOperationRefusesPendingDeliveryBeforeCallingOperation(): void
    {
        $git = $this->root.'/backend/.git';
        mkdir($git, 0700, true);
        $pending = $git.'/symsvel-deploy.pending';
        file_put_contents($pending, self::REVISION."\n");
        try {
            (new TechnicalMaintenanceState())->withQuiescedRequests($this->root, true, static function (): void {
                self::fail('Pending delivery must prevent recovery.');
            }, 0);
            self::fail('Expected pending delivery refusal.');
        } catch (\DomainException $error) {
            self::assertSame('documents.recovery.delivery_active', $error->getMessage());
            self::assertSame(self::REVISION."\n", file_get_contents($pending));
            self::assertFileDoesNotExist($this->marker);
        } finally {
            unlink($pending);
            rmdir($git);
            rmdir(dirname($git));
        }
    }

    public function testInvalidRevisionCannotCreateMarker(): void
    {
        try {
            (new TechnicalMaintenanceState())->enter($this->root, 'main');
            self::fail('Only an exact revision is allowed.');
        } catch (\InvalidArgumentException) {
            self::assertFileDoesNotExist($this->marker);
        }
    }
}
