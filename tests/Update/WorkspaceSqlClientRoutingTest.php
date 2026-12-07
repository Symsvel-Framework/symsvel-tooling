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
        self::assertSame(['--protocol=TCP'], WorkspaceSqlClientRouting::mysqlTransport('127.0.0.1'));
    }
}
