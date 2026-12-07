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

    public function testPreconditionIdentityPreservesExceptionFamilies(): void
    {
        $before = getenv('LC_ALL');
        try {
            foreach (['en', 'fr_FR', 'de_DE'] as $locale) {
                putenv('LC_ALL='.$locale);
                try {
                    (new ComposerTransactionRunner())->run(sys_get_temp_dir(), ['invalid']);
                    self::fail('Unsupported operation accepted');
                } catch (\InvalidArgumentException $error) {
                    self::assertSame('unsupported_operation', WorkspaceDiagnostic::reason($error));
                    self::assertSame(WorkspaceDiagnostic::message('unsupported_operation'), $error->getMessage());
                }
                $error = WorkspaceDiagnostic::domain('native_removal_refused', ['%package%'=>'symsvel-framework/module-roles']);
                self::assertInstanceOf(\DomainException::class, $error);
                self::assertStringContainsString('symsvel-framework/module-roles', $error->getMessage());
                try {
                    (new \SymSvel\Tooling\Update\ComponentUpdater())->update(sys_get_temp_dir(), 'invalid');
                    self::fail('Unsupported component accepted');
                } catch (\InvalidArgumentException $error) {
                    self::assertSame('unknown_component', WorkspaceDiagnostic::reason($error));
                }
            }
        } finally {
            putenv($before === false ? 'LC_ALL' : 'LC_ALL='.$before);
        }
    }

    public function testConsoleAndStandaloneUsageHaveStableLocalizedDiagnostics(): void
    {
        $before = getenv('LC_ALL');
        try {
            foreach (['en', 'fr_FR', 'de_DE'] as $locale) {
                putenv('LC_ALL='.$locale);
                $tester = new \Symfony\Component\Console\Tester\CommandTester(
                    new \SymSvel\Tooling\Command\SymSvelComponentUpdateCommand(sys_get_temp_dir()),
                );
                self::assertSame(2, $tester->execute(['component'=>'invalid']));
                self::assertStringContainsString('[component_invalid]', $tester->getDisplay());
                self::assertStringContainsString(WorkspaceDiagnostic::message('component_invalid'), $tester->getDisplay());
                $process = new \Symfony\Component\Process\Process([
                    PHP_BINARY, dirname(__DIR__, 2).'/bin/symsvel-composer-transaction.php', 'update-back', '--invalid',
                ], sys_get_temp_dir(), ['LC_ALL'=>$locale]);
                self::assertSame(2, $process->run());
                self::assertStringContainsString('[launcher_back_usage]', $process->getErrorOutput());
                self::assertStringContainsString(WorkspaceDiagnostic::message('launcher_back_usage', ['%operation%'=>'update-back']), $process->getErrorOutput());
            }
        } finally {
            putenv($before === false ? 'LC_ALL' : 'LC_ALL='.$before);
        }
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
