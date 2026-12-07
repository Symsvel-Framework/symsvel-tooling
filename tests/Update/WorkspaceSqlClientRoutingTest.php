<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Update;

use PHPUnit\Framework\TestCase;
use SymSvel\Tooling\Update\WorkspaceDatabaseTarget;
use SymSvel\Tooling\Update\WorkspaceSqlClientRouting;

final class WorkspaceSqlClientRoutingTest extends TestCase
{
    public function testPostgresRoutingOverridesAreRefusedWithoutDisclosure(): void
    {
        foreach (['PGHOSTADDR', 'PGSERVICE', 'PGOPTIONS', 'PGPORT'] as $name) {
            $before = getenv($name);
            putenv($name.'=private-routing-override');
            try {
                WorkspaceDatabaseTarget::fromUrl('postgresql://fixture:secret@127.0.0.1:5432/fixture');
                self::fail('Ambient routing override accepted.');
            } catch (\RuntimeException $error) {
                self::assertStringNotContainsString('secret', $error->getMessage());
                self::assertStringNotContainsString('private-routing-override', $error->getMessage());
            } finally {
                putenv($before === false ? $name : $name.'='.$before);
            }
        }
    }

    public function testInstalledMysqlClientsSupportIsolatedOptions(): void
    {
        if (!getenv('SYMSVEL_TEST_MYSQL_URL') && !getenv('SYMSVEL_TEST_MARIADB_URL')) {
            self::markTestSkipped('Dedicated native MySQL/MariaDB qualification not configured.');
        }
        foreach (['mysql', 'mysqldump'] as $client) {
            $options = WorkspaceSqlClientRouting::mysqlClientOptions($client);
            self::assertSame('--no-defaults', $options[0]);
            $process = new \Symfony\Component\Process\Process(
                [$client, ...$options, '--version'],
                null,
                WorkspaceSqlClientRouting::mysqlEnvironment(''),
            );
            $process->run();
            self::assertTrue($process->isSuccessful(), $client.' refused isolated client options.');
        }
    }

    public function testMissingNativeRestoreClientIsRefusedBeforeCheckpoint(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Isolated Unix PATH fixture.');
        }
        $root = sys_get_temp_dir().'/symsvel-client-preflight-'.bin2hex(random_bytes(8));
        mkdir($root.'/bin', 0700, true);
        mkdir($root.'/backend', 0700);
        // Both the identity and capture executable work. The restore tool
        // is missing. No actual database or Composer process may be needed.
        foreach (['psql', 'pg_dump'] as $name) {
            file_put_contents($root.'/bin/'.$name, "#!/bin/sh\nexit 0\n");
            chmod($root.'/bin/'.$name, 0700);
        }
        $backend = $root.'/backend';
        file_put_contents($backend.'/composer.json', '{}');
        file_put_contents($backend.'/composer.lock', '{"packages":[]}');
        file_put_contents($backend.'/.env.local', 'DATABASE_URL="postgresql://fixture:secret@127.0.0.1:5432/fixture"'."\n");
        $source = <<<'PHP'
require $argv[1];
try {
    (new \SymSvel\Tooling\Composer\ComposerTransactionRunner(commandRunner: static function (): void {
        throw new LogicException('composer must not run');
    }))->run($argv[2], ['update']);
} catch (\SymSvel\Tooling\Update\WorkspaceOperationException $error) {
    echo json_encode([$error->reason, $error->getMessage()]);
    exit(0);
}
exit(1);
PHP;
        try {
            $process = new \Symfony\Component\Process\Process([PHP_BINARY, '-r', $source, '--', dirname(__DIR__, 2).'/vendor/autoload.php', $backend],
                $backend, ['PATH'=>$root.'/bin', 'APP_ENV'=>false, 'DATABASE_URL'=>false, 'SYMFONY_DOTENV_VARS'=>false,
                    'PGHOSTADDR'=>false, 'PGSERVICE'=>false, 'PGSERVICEFILE'=>false, 'PGOPTIONS'=>false, 'PGPORT'=>false,
                    'PGTARGETSESSIONATTRS'=>false, 'PGLOADBALANCEHOSTS'=>false, 'LC_ALL'=>'en']);
            $process->mustRun();
            $error = json_decode($process->getOutput(), true, 16, JSON_THROW_ON_ERROR);
            self::assertSame('database_client_unavailable', $error[0]);
            self::assertStringContainsString('pg_restore', $error[1]);
            self::assertStringNotContainsString('secret', $error[1]);
            self::assertDirectoryDoesNotExist($backend.'/.symsvel/transactions');
            self::assertSame('', file_get_contents($root.'/.symsvel/development-transaction.lock'));
        } finally {
            (new \Symfony\Component\Filesystem\Filesystem())->remove($root);
        }
    }

    public function testClientEnvironmentAndTransportAreExplicit(): void
    {
        $postgres = WorkspaceSqlClientRouting::postgresEnvironment('fixture');
        self::assertSame('fixture', $postgres['PGPASSWORD']);
        self::assertFalse($postgres['PGHOSTADDR']);
        self::assertFalse($postgres['PGSERVICE']);
        self::assertFalse($postgres['PGOPTIONS']);
        $mysql = WorkspaceSqlClientRouting::mysqlEnvironment('fixture');
        self::assertSame('fixture', $mysql['MYSQL_PWD']);
        self::assertFalse($mysql['MYSQL_TCP_PORT']);
        self::assertFalse($mysql['MYSQL_UNIX_PORT']);
        self::assertSame('', $mysql['MYSQL_TEST_LOGIN_FILE']);
        self::assertSame(['--protocol=TCP'], WorkspaceSqlClientRouting::mysqlTransport('127.0.0.1'));
    }
}
