<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Update;

use PHPUnit\Framework\TestCase;
use SymSvel\Tooling\Update\WorkspaceSqlIdentity;

final class WorkspaceSqlIdentityTest extends TestCase
{
    public function testIdentityNormalizesOnlySqlScalarTypes(): void
    {
        $identity = WorkspaceSqlIdentity::decode('["fixture","server",3306,1,"8.4"]');
        self::assertSame(['fixture','server','3306','1','8.4'], $identity);
        WorkspaceSqlIdentity::assertMatches($identity, $identity);
        foreach (['[]', '{"secret":"private"}', '["db",null,1,2]', 'private error'] as $invalid) {
            try {
                WorkspaceSqlIdentity::decode($invalid);
                self::fail('Invalid SQL identity accepted.');
            } catch (\RuntimeException $error) {
                self::assertStringNotContainsString('private', $error->getMessage() === 'private error' ? '' : str_replace('private connection configuration', '', $error->getMessage()));
                self::assertNull($error->getPrevious());
            }
        }
    }

    public function testMaintenanceDatabaseMustBeOnSameInstance(): void
    {
        $identity = ['fixture','127.0.0.1','5432','1234.000000'];
        WorkspaceSqlIdentity::assertMatches($identity, ['postgres','127.0.0.1','5432','1234.000000'], false);
        $this->expectException(\RuntimeException::class);
        WorkspaceSqlIdentity::assertMatches($identity, ['postgres','127.0.0.1','5432','1235.000000'], false);
    }
}
