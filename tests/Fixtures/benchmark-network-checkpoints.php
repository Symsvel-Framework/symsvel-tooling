<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;
use SymSvel\Tooling\Filesystem\NativeTreeRemoval;
use SymSvel\Tooling\Update\WorkspaceDatabaseBackup;
use SymSvel\Tooling\Update\WorkspaceSqlClientRouting;

require dirname(__DIR__, 2).'/vendor/autoload.php';

// Only the isolated GitHub-hosted CI services, never a caller-provided URL.
$password = getenv('SYMSVEL_CI_POSTGRES_PASSWORD');
if (PHP_OS_FAMILY !== 'Linux' || getenv('GITHUB_ACTIONS') !== 'true'
    || getenv('RUNNER_ENVIRONMENT') !== 'github-hosted' || $password !== 'symsvel_ci_only'
    || $argc !== 1) {
    throw new LogicException('benchmark.isolated_ci_required');
}

function check(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new LogicException($reason);
    }
}

function measure(callable $operation, array &$measurements, string $name): mixed
{
    $start = hrtime(true);
    $value = $operation();
    $measurements[$name] = round((hrtime(true) - $start) / 1e6, 2);
    return $value;
}

foreach (['postgresql' => 5432, 'mysql' => 3306, 'mariadb' => 3307] as $driver => $port) {
    $postgres = $driver === 'postgresql';
    $user = $postgres ? 'symsvel_ci' : 'root';
    $database = 'symsvel_bench_'.bin2hex(random_bytes(8));
    $url = $driver.'://'.$user.':'.rawurlencode($password).'@127.0.0.1:'.$port.'/'.$database;
    $root = sys_get_temp_dir().'/'.$database;
    check(mkdir($root, 0700), 'benchmark.mkdir');
    $created = false;
    $connection = null;
    $statement = null;
    $measurements = [];
    $backup = new WorkspaceDatabaseBackup(strictDevelopmentRouting: true);

    if ($postgres) {
        WorkspaceSqlClientRouting::assertPostgresEnvironment();
        $args = ['psql', '--no-psqlrc', '--no-password', '--set=ON_ERROR_STOP=1',
            '--host=127.0.0.1', '--port=5432', '--username='.$user, '--dbname=postgres'];
        $env = WorkspaceSqlClientRouting::postgresEnvironment($password);
        $option = '--command=';
    } else {
        $args = ['mysql', ...WorkspaceSqlClientRouting::mysqlClientOptions('mysql'),
            '--protocol=TCP', '--host=127.0.0.1', '--port='.$port, '--user='.$user];
        $env = WorkspaceSqlClientRouting::mysqlEnvironment($password);
        $option = '--execute=';
    }
    $admin = static function (string $sql) use ($args, $env, $option): void {
        $process = new Process([...$args, $option.$sql], null, $env, timeout: 60);
        $process->run();
        check($process->isSuccessful(), 'benchmark.admin_failed');
    };
    $connect = static function () use ($postgres, $port, $database, $user, $password): PDO {
        return new PDO(($postgres ? 'pgsql' : 'mysql').':host=127.0.0.1;port='.$port.';dbname='.$database,
            $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    };

    try {
        $admin('CREATE DATABASE '.$database);
        $created = true;
        $connection = $connect();
        $tables = 24;
        $rowsPerTable = 2500;
        // A moderately wide catalogue and 60,000 ordinary rows. Use batched
        // inserts and varied deterministic values, including NULL and duplicates.
        for ($i = 0; $i < $tables; ++$i) {
            $table = 'bench_table_'.$i;
            $connection->exec('CREATE TABLE '.$table.' (id INTEGER PRIMARY KEY, label VARCHAR(256) NOT NULL, nullable_value VARCHAR(32))');
            $connection->beginTransaction();
            $statement = $connection->prepare('INSERT INTO '.$table.' (id,label,nullable_value) VALUES '
                .implode(',', array_fill(0, 100, '(?,?,?)')));
            for ($offset = 0; $offset < $rowsPerTable; $offset += 100) {
                $values = [];
                for ($j = 0; $j < 100; ++$j) {
                    $id = $offset + $j;
                    $values[] = $id;
                    $values[] = implode('', array_map(static fn (int $n): string => hash('sha256', $i.':'.$id.':'.$n), range(0, 3)));
                    $values[] = $id % 3 === 0 ? null : 'repeated';
                }
                $statement->execute($values);
            }
            $connection->commit();
        }
        // Release all PDO references before the native database-level restore.
        $statement = null;
        $connection = null;
        // Fixture-only access to the exact production-independent strict native
        // fingerprint routine. No new public runtime API for instrumentation.
        $fingerprint = new ReflectionMethod(WorkspaceDatabaseBackup::class, 'networkIntegrity');
        $parts = parse_url($url);
        check(is_array($parts), 'benchmark.url');
        memory_reset_peak_usage();
        $startMemory = memory_get_usage(true);
        $integrity = measure(static fn () => $fingerprint->invoke($backup, $parts, $driver), $measurements, 'standalone_fingerprint_ms');
        $checkpoint = measure(static fn () => $backup->capture($root, $url), $measurements, 'strict_capture_ms');
        check($checkpoint['integrity'] === $integrity, 'benchmark.capture_integrity');
        $archiveBytes = filesize($checkpoint['path']);
        check(is_int($archiveBytes) && $archiveBytes > 0, 'benchmark.archive');

        $connection = $connect();
        $connection->exec("UPDATE bench_table_0 SET label='mutated' WHERE id=0");
        $connection->exec('CREATE TABLE bench_added (id INTEGER)');
        $connection = null;
        measure(static fn () => $backup->restore($url, $checkpoint), $measurements, 'strict_restore_ms');
        $peakMemory = memory_get_peak_usage(true);
        $restored = measure(static fn () => $fingerprint->invoke($backup, $parts, $driver), $measurements, 'restored_fingerprint_ms');
        check($restored === $integrity, 'benchmark.restored_integrity');
        $connection = $connect();
        $expected = implode('', array_map(static fn (int $n): string => hash('sha256', '0:0:'.$n), range(0, 3)));
        check($connection->query('SELECT label FROM bench_table_0 WHERE id=0')->fetchColumn() === $expected, 'benchmark.restored_value');
        $scope = $postgres ? "table_schema='public'" : 'table_schema=DATABASE()';
        check((int) $connection->query("SELECT COUNT(*) FROM information_schema.tables WHERE $scope AND table_name='bench_added'")->fetchColumn() === 0, 'benchmark.added_table_removed');
        $connection = null;
        $backup->discard($checkpoint);
        echo json_encode([
            'driver' => $driver,
            'tables' => $tables,
            'rows' => $tables * $rowsPerTable,
            'label_logical_bytes' => $tables * $rowsPerTable * 256,
            'archive_bytes' => $archiveBytes,
            'timings' => $measurements,
            'php_memory_start_bytes' => $startMemory,
            'php_memory_peak_bytes' => $peakMemory,
            'verified' => true,
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
    } finally {
        $statement = null;
        $connection = null;
        try {
            // Drop only the freshly created, random database, never the CI
            // integration database or a name supplied by an operator.
            if ($created) {
                $admin('DROP DATABASE IF EXISTS '.$database);
            }
        } finally {
            NativeTreeRemoval::remove($root);
        }
    }
}
