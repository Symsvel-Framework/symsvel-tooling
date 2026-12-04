<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Composer;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use SymSvel\Tooling\Composer\MigrationReceiptSnapshot;

final class MigrationReceiptSnapshotTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/symsvel-receipts-'.bin2hex(random_bytes(8));
        mkdir($this->root.'/.symsvel', 0700, true);
        mkdir($this->root.'/checkpoint');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    public function testRestoresExactPriorReceiptAfterDatabaseRollback(): void
    {
        $path = $this->root.'/.symsvel/migrations.json';
        $before = "{\"schema\":1,\"entries\":{}}\n";
        file_put_contents($path, $before);
        $snapshot = new MigrationReceiptSnapshot($this->root, $this->root.'/checkpoint');
        $snapshot->capture();
        file_put_contents($path, '{"schema":1,"entries":{"new":true}}');
        $snapshot->restore();
        self::assertSame($before, file_get_contents($path));
    }

    public function testRemovesReceiptCreatedByFailedTransaction(): void
    {
        $path = $this->root.'/.symsvel/migrations.json';
        $snapshot = new MigrationReceiptSnapshot($this->root, $this->root.'/checkpoint');
        $snapshot->capture();
        file_put_contents($path, '{"schema":1,"entries":{}}');
        $snapshot->restore();
        self::assertFileDoesNotExist($path);
    }

    public function testCorruptedCheckpointCannotReplaceCurrentReceipt(): void
    {
        $path = $this->root.'/.symsvel/migrations.json';
        file_put_contents($path, 'before');
        $snapshot = new MigrationReceiptSnapshot($this->root, $this->root.'/checkpoint');
        $snapshot->capture();
        file_put_contents($path, 'after');
        file_put_contents($this->root.'/checkpoint/migration-receipts.json', 'corrupted');
        try {
            $snapshot->restore();
            self::fail('Corrupted receipt backup accepted.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Invalid migration receipt checkpoint', $error->getMessage());
        }
        self::assertSame('after', file_get_contents($path));
    }
}
