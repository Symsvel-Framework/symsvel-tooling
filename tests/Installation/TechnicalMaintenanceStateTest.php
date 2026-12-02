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
