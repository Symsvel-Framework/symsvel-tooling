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
