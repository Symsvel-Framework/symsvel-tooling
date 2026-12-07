<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Update;

use PHPUnit\Framework\TestCase;
use SymSvel\Tooling\Update\WorkspaceNetworkIntegrity;

final class WorkspaceNetworkIntegrityTest extends TestCase
{
    public function testCatalogOrderAndRowCountsAreVerifiedIndependently(): void
    {
        $queries = [];
        $fixture = static function (string $count, string $type, bool $reverse = false) use (&$queries): callable {
            return static function (string $sql) use ($count, $type, $reverse, &$queries): string {
                $queries[] = $sql;
                if (str_contains($sql, 'information_schema.tables')) {
                    $records = ['["fixture","view","VIEW"]', '["fixture","table","BASE TABLE"]'];
                    return implode("\n", $reverse ? array_reverse($records) : $records);
                }
                if (str_contains($sql, 'information_schema.columns')) {
                    return json_encode(['fixture','table','value',1,$type,'YES',null,null,null,null,null,null,$type,'', '',null], JSON_THROW_ON_ERROR);
                }
                self::assertSame('SELECT COUNT(*) FROM '.chr(96).'fixture'.chr(96).'.'.chr(96).'table'.chr(96), $sql);
                return $count."\n";
            };
        };
        $stream = static function (int $count, string $digit = 'a'): callable {
            return static function (string $sql, callable $consume) use ($count, $digit): void {
                self::assertStringContainsString('SHA2(CONCAT(', $sql);
                self::assertStringContainsString('ORDER BY BINARY digest', $sql);
                // Split records at arbitrary pipe boundaries.
                $consume(substr(str_repeat($digit, 64), 0, 17));
                $consume(str_repeat($digit, 47)."\n".str_repeat(str_repeat($digit, 64)."\n", $count - 1));
            };
        };
        $original = WorkspaceNetworkIntegrity::fingerprint('mysql', $fixture('3', 'text'), $stream(3));
        self::assertSame($original, WorkspaceNetworkIntegrity::fingerprint('mysql', $fixture('3', 'text', true), $stream(3)));
        $rows = WorkspaceNetworkIntegrity::fingerprint('mysql', $fixture('4', 'text'), $stream(4));
        self::assertSame($original['catalog_sha256'], $rows['catalog_sha256']);
        self::assertNotSame($original['rows_sha256'], $rows['rows_sha256']);
        $schema = WorkspaceNetworkIntegrity::fingerprint('mysql', $fixture('3', 'varchar'), $stream(3));
        self::assertNotSame($original['catalog_sha256'], $schema['catalog_sha256']);
        self::assertSame($original['rows_sha256'], $schema['rows_sha256']);
        $changed = WorkspaceNetworkIntegrity::fingerprint('mysql', $fixture('3', 'text'), $stream(3, 'b'));
        self::assertSame($original['catalog_sha256'], $changed['catalog_sha256']);
        self::assertSame($original['rows_sha256'], $changed['rows_sha256']);
        self::assertNotSame($original['data_sha256'], $changed['data_sha256']);
        self::assertCount(15, $queries);
        $this->expectException(\RuntimeException::class);
        WorkspaceNetworkIntegrity::assertMatches($original, $rows);
    }

    public function testMalformedMetadataFailsWithoutLeakingClientOutput(): void
    {
        try {
            WorkspaceNetworkIntegrity::fingerprint('postgresql', static fn (): string => 'private metadata secret', static function (): void {});
            self::fail('Malformed catalog accepted.');
        } catch (\RuntimeException $error) {
            self::assertStringNotContainsString('secret', $error->getMessage());
            self::assertNull($error->getPrevious());
        }
    }
}
