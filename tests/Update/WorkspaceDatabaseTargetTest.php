<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Update;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use SymSvel\Tooling\Update\WorkspaceDatabaseTarget;

final class WorkspaceDatabaseTargetTest extends TestCase
{
    public function testNativeDbalParametersAndCanonicalCheckpoint(): void
    {
        $url = 'postgresql://user:p%40ss@localhost:5433/project?serverVersion=17';
        $target = WorkspaceDatabaseTarget::fromUrl($url);
        self::assertSame($url, $target->childEnvironment()['DATABASE_URL']);
        self::assertSame('postgresql://user:p%40ss@localhost:5433/project', $target->checkpointUrl());
        $connection = DriverManager::getConnection([
            'driver' => 'pdo_pgsql', 'host' => 'localhost', 'port' => 5433,
            'dbname' => 'project', 'user' => 'user', 'password' => 'p@ss',
        ]);
        $target->assertConnectionParameters($connection->getParams());
        foreach ([['dbname' => 'different'], ['port' => 5432], ['host' => 'different'], ['unix_socket' => '/tmp/socket'], ['replica' => ['a' => []]]] as $override) {
            try {
                $target->assertConnectionParameters($override + $connection->getParams());
                self::fail('Mismatched DBAL connection authorized.');
            } catch (\RuntimeException $error) {
                self::assertStringNotContainsString('p@ss', $error->getMessage());
            }
        }
    }

    public function testMysqlAndMariaDbNativeSetupUrls(): void
    {
        foreach (['8.4.0', 'mariadb-11.4.0'] as $version) {
            $url = 'mysql://user:secret@127.0.0.1:3307/project?serverVersion='.$version.'&charset=utf8mb4';
            $target = WorkspaceDatabaseTarget::fromUrl($url);
            self::assertSame('mysql://user:secret@127.0.0.1:3307/project', $target->checkpointUrl());
            self::assertSame($url, $target->childEnvironment()['DATABASE_URL']);
        }
    }

    public function testSqliteSetupPathAndExactDatabaseFiles(): void
    {
        $backend = sys_get_temp_dir().'/symsvel-sqlite-'.bin2hex(random_bytes(8));
        mkdir($backend.'/var', 0775, true);
        try {
            $database = new \PDO('sqlite:'.$backend.'/var/db.sqlite');
            $database->exec('CREATE TABLE fixture (id INTEGER)');
            $database = null;
            $target = WorkspaceDatabaseTarget::fromUrl('sqlite:///%kernel.project_dir%/var/db.sqlite', $backend);
            $path = str_replace('\\', '/', realpath($backend.'/var/db.sqlite'));
            self::assertSame([$path, $path.'-wal', $path.'-shm', $path.'-journal'], $target->databaseFiles());
            $target->assertConnectionParameters(['driver' => 'pdo_sqlite', 'path' => $path]);
            $relative = WorkspaceDatabaseTarget::fromUrl('sqlite:///var/db.sqlite', $backend);
            self::assertSame($target->checkpointUrl(), $relative->checkpointUrl());
            self::assertSame($target->childEnvironment(), $relative->childEnvironment());
            if (PHP_OS_FAMILY !== 'Windows') {
                symlink($path, $path.'-wal');
                try {
                    $target->assertSafeFiles();
                    self::fail('Linked SQLite sidecar accepted.');
                } catch (\RuntimeException) {
                    self::assertTrue(is_link($path.'-wal'));
                }
            }
        } finally {
            (new \Symfony\Component\Filesystem\Filesystem())->remove($backend);
        }
    }

    public function testTargetChangingQueryOptionsAndSystemDatabasesAreRejected(): void
    {
        foreach ([
            'postgresql://user:secret@localhost/project?dbname=other',
            'postgresql://user:secret@localhost/project?host=other',
            'postgresql://user:secret@localhost/project?driver=pdo_mysql',
            'postgresql://user:secret@localhost/project?sslmode=require',
            'postgresql://user:secret@localhost/project?charset=utf8%26dbname=other',
            'postgresql://user:secret@localhost/postgres',
            'mysql://user:secret@localhost/mysql',
            'sqlite:///%kernel.project_dir%/var/project.sqlite',
        ] as $url) {
            try {
                WorkspaceDatabaseTarget::fromUrl($url);
                self::fail('Unsupported target accepted.');
            } catch (\RuntimeException $error) {
                self::assertStringNotContainsString('secret', $error->getMessage());
                self::assertNull($error->getPrevious());
            }
        }
    }
}
