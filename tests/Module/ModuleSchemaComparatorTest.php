<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Module;

use PHPUnit\Framework\TestCase;
use SymSvel\Tooling\Module\ModuleSchemaComparator;

final class ModuleSchemaComparatorTest extends TestCase
{
    public function testOnlyComparesOwnedTablesAndDoesNotMutateInput(): void
    {
        $database = new ComparatorFakeSchema(['orders', 'users']);
        $desired = new ComparatorFakeSchema(['orders']);
        $manager = new ComparatorFakeManager($database);
        $connection = new ComparatorFakeConnection($manager);

        $result = (new ModuleSchemaComparator())->compare($connection, $desired, [
            'orders' => ['manifest' => ['tables' => ['orders']]],
            'users' => ['manifest' => ['tables' => ['users']]],
        ], 'orders');

        self::assertSame(['orders'], $result['tables']);
        self::assertSame(['orders'], $result['diff']->before);
        self::assertSame(['orders'], $result['diff']->after);
        self::assertSame(['orders', 'users'], $database->names());
        self::assertSame(1, $manager->comparisons);
        self::assertFalse($result['changed']);
    }

    public function testMarksNewTableAsChange(): void
    {
        $manager = new ComparatorFakeManager(new ComparatorFakeSchema(['users']));
        $result = (new ModuleSchemaComparator())->compare(
            new ComparatorFakeConnection($manager),
            new ComparatorFakeSchema(['orders']),
            [
                'orders' => ['manifest' => ['tables' => ['orders']]],
                'users' => ['manifest' => ['tables' => ['users']]],
            ],
            'orders',
        );
        self::assertTrue($result['changed']);
        self::assertSame(['orders'], $result['tables']);
    }

    public function testRejectsIncomingForeignKeyFromOtherModule(): void
    {
        $manager = new ComparatorFakeManager(new ComparatorFakeSchema(['orders', 'users'], ['users' => ['orders']]));
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Incoming foreign key from external table');
        try {
            (new ModuleSchemaComparator())->compare(new ComparatorFakeConnection($manager), new ComparatorFakeSchema(['orders']), [
                'orders' => ['manifest' => ['tables' => ['orders']]],
                'users' => ['manifest' => ['tables' => ['users']]],
            ], 'orders');
        } finally {
            self::assertSame(0, $manager->comparisons);
        }
    }

    public function testRejectsIncomingForeignKeyEvenWhenTargetEntityWasRemoved(): void
    {
        $manager = new ComparatorFakeManager(new ComparatorFakeSchema(['orders', 'users'], ['users' => ['orders']]));
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Incoming foreign key from external table');
        (new ModuleSchemaComparator())->compare(new ComparatorFakeConnection($manager), new ComparatorFakeSchema([]), [
            'orders' => ['manifest' => ['tables' => ['orders']]],
            'users' => ['manifest' => ['tables' => ['users']]],
        ], 'orders');
    }

    public function testRejectsMissingExternalForeignKeyTarget(): void
    {
        $manager = new ComparatorFakeManager(new ComparatorFakeSchema(['orders']));
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Referenced table missing from database');
        try {
            (new ModuleSchemaComparator())->compare(new ComparatorFakeConnection($manager), new ComparatorFakeSchema(['orders'], ['orders' => ['users']]), [
                'orders' => ['manifest' => ['tables' => ['orders']]],
                'users' => ['manifest' => ['tables' => ['users']]],
            ], 'orders');
        } finally {
            self::assertSame(0, $manager->comparisons);
        }
    }

    public function testRealDbalManualTablesRemainUntouchedAndOwned(): void
    {
        $connection = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        try {
            $connection->executeStatement('PRAGMA foreign_keys = ON');
            $connection->executeStatement('CREATE TABLE users (id INTEGER PRIMARY KEY)');
            $connection->executeStatement('CREATE TABLE avatars (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL REFERENCES users(id))');
            $connection->executeStatement('CREATE TABLE operations (id INTEGER PRIMARY KEY)');
            $connection->executeStatement('INSERT INTO users (id) VALUES (1)');
            $connection->executeStatement('INSERT INTO avatars (id, user_id) VALUES (5, 1)');
            $connection->executeStatement('INSERT INTO operations (id) VALUES (7)');
            $modules = ['users' => ['manifest' => [
                'tables' => ['users', 'avatars', 'operations'],
                'manualTables' => ['avatars', 'operations'],
            ]]];
            $desired = $connection->createSchemaManager()->introspectSchema();
            $desired->dropTable('avatars');
            $desired->dropTable('operations');
            $result = (new ModuleSchemaComparator())->compare($connection, $desired, $modules, 'users');
            self::assertFalse($result['changed']);
            self::assertSame(['users'], $result['tables']);
            self::assertSame([], $result['diff']->getDroppedTables());

            // Exercise the incoming FK guard with an otherwise supported ORM change.
            $desired->getTable('users')->addColumn('display_name', 'string', ['length' => 80, 'notnull' => false]);
            try {
                (new ModuleSchemaComparator())->compare($connection, $desired, $modules, 'users');
                self::fail('Incoming manual-table FK was ignored.');
            } catch (\DomainException $failure) {
                self::assertStringContainsString('Incoming foreign key from external table: avatars -> users', $failure->getMessage());
            }
            self::assertSame(1, (int) $connection->fetchOne('SELECT user_id FROM avatars WHERE id = 5'));
            self::assertSame(7, (int) $connection->fetchOne('SELECT id FROM operations'));
            self::assertFalse($connection->createSchemaManager()->introspectSchema()->getTable('users')->hasColumn('display_name'));
            $modules['other'] = ['manifest' => ['tables' => ['avatars']]];
            $this->expectException(\DomainException::class);
            $this->expectExceptionMessage('declared by multiple modules');
            (new ModuleSchemaComparator())->compare($connection, $desired, $modules, 'users');
        } finally {
            $connection->close();
        }
    }

    public function testManualTableWithoutIncomingReferenceDoesNotBlockOrdinaryDiff(): void
    {
        $manager = new ComparatorFakeManager(new ComparatorFakeSchema(['users', 'operations']));
        $result = (new ModuleSchemaComparator())->compare(new ComparatorFakeConnection($manager), new ComparatorFakeSchema(['users', 'preferences']), [
            'users' => ['manifest' => [
                'tables' => ['users', 'preferences', 'operations'],
                'manualTables' => ['operations'],
            ]],
        ], 'users');
        self::assertTrue($result['changed']);
        self::assertSame(['preferences'], $result['diff']->getCreatedTables());
        self::assertSame([], $result['diff']->getDroppedTables());
    }

    public function testRefusesConflictBeforeComparing(): void
    {
        $manager = new ComparatorFakeManager(new ComparatorFakeSchema(['orders']));
        try {
            (new ModuleSchemaComparator())->compare(new ComparatorFakeConnection($manager), new ComparatorFakeSchema(['orders']), [
                'orders' => ['manifest' => ['tables' => ['orders']]],
                'users' => ['manifest' => ['tables' => ['orders']]],
            ], 'orders');
            self::fail('Expected ownership conflict.');
        } catch (\DomainException $e) {
            self::assertSame(0, $manager->comparisons);
        }
    }
}

final class ComparatorFakeConnection
{
    public function __construct(private readonly ComparatorFakeManager $manager) {}
    public function createSchemaManager(): ComparatorFakeManager { return $this->manager; }
}

final class ComparatorFakeManager
{
    public int $comparisons = 0;
    public function __construct(private readonly ComparatorFakeSchema $database) {}
    public function introspectSchema(): ComparatorFakeSchema { return $this->database; }
    public function createComparator(): self { return $this; }
    public function compareSchemas(object $before, object $after): object
    {
        ++$this->comparisons;
        return new class($before->names(), $after->names()) {
            public function __construct(public array $before, public array $after) {}
            public function getCreatedSchemas(): array { return []; }
            public function getDroppedSchemas(): array { return []; }
            public function getCreatedSequences(): array { return []; }
            public function getDroppedSequences(): array { return []; }
            public function getAlteredSequences(): array { return []; }
            public function getCreatedTables(): array { return array_values(array_diff($this->after, $this->before)); }
            public function getDroppedTables(): array { return array_values(array_diff($this->before, $this->after)); }
            public function getAlteredTables(): array { return []; }
        };
    }
}

final class ComparatorFakeSchema
{
    /** @param list<string> $names */
    public function __construct(private array $names, private array $references = []) {}
    public function getTables(): array
    {
        return array_map(fn (string $name): object => new class($name, $this->references[$name] ?? []) {
            public function __construct(private readonly string $name, private readonly array $targets) {}
            public function getName(): string { return $this->name; }
            public function getForeignKeys(): array
            {
                return array_map(static fn (string $target): object => new class($target) {
                    public function __construct(private readonly string $target) {}
                    public function getForeignTableName(): string { return $this->target; }
                }, $this->targets);
            }
        }, $this->names);
    }
    public function dropTable(string $name): void
    {
        $this->names = array_values(array_filter($this->names, static fn (string $item): bool => $item !== $name));
    }
    public function names(): array
    {
        $names = $this->names;
        sort($names, SORT_STRING);
        return $names;
    }
}
