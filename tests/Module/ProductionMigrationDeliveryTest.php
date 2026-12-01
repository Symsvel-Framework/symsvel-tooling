<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Module;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use SymSvel\Tooling\Module\ModuleMigrationCompiler;
use SymSvel\Tooling\Module\ModuleMigrationRegistry;
use SymSvel\Tooling\Module\ProductionMigrationDelivery;

final class ProductionMigrationDeliveryTest extends TestCase
{
    private string $root;
    private string $backend;
    private string $database;
    private Connection $connection;
    private array $source;
    private string $version = 'DoctrineMigrations\\Version20261201000001';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/symsvel-production-'.bin2hex(random_bytes(6));
        $this->backend = $this->root.'/backend';
        mkdir($this->backend, 0700, true);
        mkdir($this->root.'/.symsvel', 0700);
        file_put_contents($this->root.'/.symsvel/setup.json', '{"schema":1,"status":"completed"}');
        $this->database = $this->root.'/database.sqlite';
        file_put_contents($this->backend.'/.env.local', 'DATABASE_URL=sqlite://'.$this->database."\n");
        $this->connection = DriverManager::getConnection(['driver'=>'pdo_sqlite','path'=>$this->database]);
        $this->connection->executeStatement('CREATE TABLE doctrine_migration_versions (version VARCHAR(191) PRIMARY KEY)');
        $this->connection->executeStatement('CREATE TABLE retained (value VARCHAR(32))');
        $this->connection->insert('retained', ['value'=>'original']);
        $path = $this->root.'/source.php';
        file_put_contents($path, '<?php class Source { public function up($schema): void {} public function down($schema): void {} }');
        $this->source = ['module'=>'example','name'=>'Version20261201000001.php','path'=>$path,'sha256'=>hash_file('sha256',$path)];
        (new ModuleMigrationCompiler())->compile($this->backend, [$this->source]);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $item) {
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    private function deliver(callable $migrate, callable $sync, bool $verified = false, ?array $sources = null): string
    {
        return (new ProductionMigrationDelivery())->deliver($this->backend, $this->connection, 'sqlite://'.$this->database, $sources ?? [$this->source], $migrate, $sync, $verified);
    }

    public function testReceiptsFollowDoctrineAndRetryDoesNotReplayConfirmedSql(): void
    {
        $registry = new ModuleMigrationRegistry();
        $compiled = file_get_contents($this->backend.'/migrations/'.$this->source['name']);
        try {
            $this->deliver(function () use ($registry): void {
                self::assertSame([], $registry->read($this->root));
                $this->connection->insert('doctrine_migration_versions', ['version'=>$this->version]);
            }, static function (): void { throw new \RuntimeException('sync interrupted'); });
            self::fail('Expected interruption');
        } catch (\RuntimeException $error) {
            self::assertSame('sync interrupted', $error->getMessage());
        }
        self::assertCount(1, $registry->read($this->root));
        self::assertFileExists($this->root.'/.symsvel/production-migrations.json');
        $backup = $this->deliver(static function (): void { self::fail('Confirmed SQL replayed'); }, static function (): void {});
        self::assertFileExists($backup);
        self::assertFileDoesNotExist($this->root.'/.symsvel/production-migrations.json');
        self::assertSame($compiled, file_get_contents($this->backend.'/migrations/'.$this->source['name']));
        self::assertSame('original', $this->connection->fetchOne('SELECT value FROM retained'));
    }

    public function testMissingDoctrineReceiptRequiresManualVerificationBeforeRetry(): void
    {
        try {
            $this->deliver(static function (): void { throw new \RuntimeException('SQL interrupted'); }, static function (): void {});
            self::fail('Expected interruption');
        } catch (\RuntimeException $error) {
            self::assertSame('SQL interrupted', $error->getMessage());
        }
        self::assertSame([], (new ModuleMigrationRegistry())->read($this->root));
        try {
            $this->deliver(static function (): void { self::fail('Unsafe replay'); }, static function (): void {});
            self::fail('Expected refusal');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('inspect SQL state', $error->getMessage());
        }
        $this->deliver(function (): void {
            $this->connection->insert('doctrine_migration_versions', ['version'=>$this->version]);
        }, static function (): void {}, true);
        self::assertCount(1, (new ModuleMigrationRegistry())->read($this->root));
    }

    public function testMissingCompiledMigrationNeverTriggersCompilation(): void
    {
        unlink($this->backend.'/migrations/'.$this->source['name']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Missing or invalid versioned Doctrine migration');
        $this->deliver(static function (): void { self::fail('SQL called'); }, static function (): void {});
    }

    public function testRemovedIntegratedSourceRefused(): void
    {
        (new ModuleMigrationRegistry())->write($this->root, ['example/'.$this->source['name']=>['sha256'=>$this->source['sha256'],'doctrine'=>$this->version]]);
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Missing integrated sources');
        $this->deliver(static function (): void { self::fail('SQL called'); }, static function (): void {}, false, []);
    }

    public function testUnconfirmedMigrationCannotBeRecorded(): void
    {
        try {
            $this->deliver(static function (): void {}, static function (): void { self::fail('Sync before confirmation'); });
            self::fail('Expected refusal');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('not confirmed', $error->getMessage());
        }
        self::assertSame([], (new ModuleMigrationRegistry())->read($this->root));
    }

    public function testExistingReceiptWithoutDatabaseVersionRefused(): void
    {
        (new ModuleMigrationRegistry())->write($this->root, ['example/'.$this->source['name']=>['sha256'=>$this->source['sha256'],'doctrine'=>$this->version]]);
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('no executed Doctrine version');
        $this->deliver(static function (): void { self::fail('SQL called'); }, static function (): void {});
    }
}
