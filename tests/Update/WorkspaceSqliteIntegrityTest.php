<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Update;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use SymSvel\Tooling\Update\WorkspaceSqliteIntegrity;

final class WorkspaceSqliteIntegrityTest extends TestCase
{
    public function testLogicalFingerprintDetectsDataSchemaAndHeaderChanges(): void
    {
        $probe = new Process(['sqlite3', '-version']);
        $probe->run();
        if (!$probe->isSuccessful() || !in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('Native SQLite CLI and PDO required.');
        }

        $root = sys_get_temp_dir().'/symsvel-sqlite-integrity-'.bin2hex(random_bytes(8));
        mkdir($root, 0700, true);
        $path = $root.'/db with spaces.sqlite';
        $db = new \PDO('sqlite:'.$path);
        try {
            $db->exec("CREATE TABLE fixture (id INTEGER PRIMARY KEY AUTOINCREMENT, value BLOB); INSERT INTO fixture(value) VALUES (X'000AFF');");
            $initial = WorkspaceSqliteIntegrity::fingerprint($path);
            self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $initial['sha3']);
            $db->exec("UPDATE fixture SET value=X'000BFF'");
            $changed = WorkspaceSqliteIntegrity::fingerprint($path);
            self::assertNotSame($initial['sha3'], $changed['sha3']);
            $db->exec('CREATE INDEX fixture_idx ON fixture(value)');
            $schema = WorkspaceSqliteIntegrity::fingerprint($path);
            self::assertNotSame($changed['sha3'], $schema['sha3']);
            $db->exec('PRAGMA user_version=4; PRAGMA application_id=123');
            $header = WorkspaceSqliteIntegrity::fingerprint($path);
            self::assertSame($schema['sha3'], $header['sha3']);
            self::assertSame('4', $header['user_version']);
            self::assertSame('123', $header['application_id']);
            try {
                WorkspaceSqliteIntegrity::assertMatches($schema, $header);
                self::fail('Changed header accepted.');
            } catch (\RuntimeException) {
                self::assertFileExists($path);
            }
            $bad = $root.'/bad.sqlite';
            file_put_contents($bad, 'not a SQLite database');
            try {
                WorkspaceSqliteIntegrity::fingerprint($bad);
                self::fail('Corrupt SQLite file accepted.');
            } catch (\RuntimeException $error) {
                self::assertNull($error->getPrevious());
            }
        } finally {
            $db = null;
            (new Filesystem())->remove($root);
        }
    }
}
