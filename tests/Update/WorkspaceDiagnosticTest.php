<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Update;

use PHPUnit\Framework\TestCase;
use SymSvel\Tooling\Composer\ComposerTransactionRunner;
use SymSvel\Tooling\Composer\OptionalBootstrapGuard;
use SymSvel\Tooling\Update\WorkspaceDatabaseBackup;
use SymSvel\Tooling\Update\WorkspaceDatabaseEnvironment;
use SymSvel\Tooling\Update\WorkspaceDiagnostic;
use SymSvel\Tooling\Update\WorkspaceOperationException;
use SymSvel\Tooling\Update\WorkspaceRecoveryRequired;
use SymSvel\Tooling\Update\WorkspaceTransactionLockException;

final class WorkspaceDiagnosticTest extends TestCase
{
    public function testCataloguesAndFallback(): void
    {
        $root = dirname(__DIR__, 2).'/translations/workspace_diagnostic.';
        $en = require $root.'en.php';
        $fr = require $root.'fr.php';
        self::assertSame(array_keys($en), array_keys($fr));
        foreach ($en as $key => $message) {
            self::assertNotSame('', $fr[$key]);
            self::assertSame($message, WorkspaceDiagnostic::message($key, locale: 'de_DE'));
            self::assertSame($fr[$key], WorkspaceDiagnostic::message($key, locale: 'fr_FR'));
            preg_match_all('/%[a-z_]+%/', $message, $left);
            preg_match_all('/%[a-z_]+%/', $fr[$key], $right);
            sort($left[0]);
            sort($right[0]);
            self::assertSame($left[0], $right[0], $key);
        }
    }

    public function testStableReasonsAndSafeProcessSummary(): void
    {
        $before = getenv('LC_ALL');
        try {
            foreach (['en', 'fr_FR', 'de_DE'] as $locale) {
                putenv('LC_ALL='.$locale);
                $error = WorkspaceDiagnostic::processFailure(['composer','require','https://user:private@host/repo','--token=private'], 17);
                self::assertSame('process_failed', $error->reason);
                self::assertStringContainsString('composer require', $error->getMessage());
                self::assertStringContainsString('17', $error->getMessage());
                self::assertStringNotContainsString('private', $error->getMessage());
                self::assertSame('database.resolution_failed', WorkspaceDiagnostic::reason(WorkspaceDatabaseEnvironment::error('resolution_failed')));
                self::assertSame('bootstrap.operation', WorkspaceDiagnostic::reason(OptionalBootstrapGuard::error('operation')));
                self::assertSame('lock.busy', WorkspaceDiagnostic::reason(new WorkspaceTransactionLockException('busy', 'fixture')));
                self::assertSame('recovery_required', WorkspaceDiagnostic::reason(new WorkspaceRecoveryRequired('fixture')));
            }
        } finally {
            putenv($before === false ? 'LC_ALL' : 'LC_ALL='.$before);
        }
        self::assertSame('npm run build', WorkspaceDiagnostic::operation(['npm','run','build']));
        self::assertStringNotContainsString('private', WorkspaceDiagnostic::format(new \RuntimeException('postgresql://user:private@host/db password="private value" token=private')));
    }

    public function testActualFailedChildDoesNotRepeatArgumentsOrRawOutput(): void
    {
        $method = new \ReflectionMethod(ComposerTransactionRunner::class, 'execute');
        $command = [PHP_BINARY, '-r', 'fwrite(STDERR, "fixture-secret"); exit(17);'];
        try {
            $method->invoke(new ComposerTransactionRunner(), $command, sys_get_temp_dir(), null);
            self::fail('Child must fail');
        } catch (WorkspaceOperationException $error) {
            self::assertSame('process_failed', $error->reason);
            self::assertStringContainsString('17', $error->getMessage());
            self::assertStringNotContainsString('fixture-secret', $error->getMessage());
        }
        $streamed = '';
        try {
            $method->invoke(new ComposerTransactionRunner(), $command, sys_get_temp_dir(), static function (string $chunk) use (&$streamed): void { $streamed .= $chunk; });
            self::fail('Child must fail');
        } catch (WorkspaceOperationException $error) {
            self::assertSame('process_failed', $error->reason);
            self::assertStringNotContainsString('fixture-secret', $error->getMessage());
        }
        self::assertSame('fixture-secret', $streamed);
    }

    public function testStrictDatabaseProcessNeverCopiesRawSqlDiagnostic(): void
    {
        $method = new \ReflectionMethod(WorkspaceDatabaseBackup::class, 'run');
        try {
            $method->invoke(new WorkspaceDatabaseBackup(true), [PHP_BINARY, '-r', 'fwrite(STDERR, "fixture-row-value"); exit(19);']);
            self::fail('Child must fail');
        } catch (WorkspaceOperationException $error) {
            self::assertSame('database_process_failed', $error->reason);
            self::assertStringContainsString('19', $error->getMessage());
            self::assertStringNotContainsString('fixture-row-value', $error->getMessage());
        }
    }
}
