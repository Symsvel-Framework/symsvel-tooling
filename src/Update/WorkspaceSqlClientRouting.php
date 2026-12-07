<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Update;

use SymSvel\Tooling\Process\PhpCliExecutableResolver;
use Symfony\Component\Process\Process;

/**
 * Development checkpoint client policy. Explicit connection parameters must
 * not be redirected by libpq environment or MySQL client configuration files.
 */
final class WorkspaceSqlClientRouting
{
    private const array POSTGRES_ROUTING = [
        'PGHOSTADDR', 'PGSERVICE', 'PGSERVICEFILE', 'PGOPTIONS', 'PGPORT',
        'PGTARGETSESSIONATTRS', 'PGLOADBALANCEHOSTS',
    ];

    /** Verify capture AND restore executables before a development checkpoint. */
    public static function assertClientsAvailable(string $driver): void
    {
        $clients = match ($driver) {
            'pdo_sqlite' => ['sqlite3'],
            'pdo_pgsql' => ['psql', 'pg_dump', 'pg_restore'],
            'pdo_mysql' => ['mysql', 'mysqldump'],
            default => throw WorkspaceDatabaseEnvironment::error('unsupported_target'),
        };
        foreach ($clients as $client) {
            try {
                $mysql = in_array($client, ['mysql', 'mysqldump'], true);
                $args = $mysql ? [...self::mysqlClientOptions($client), '--version'] : [$client === 'sqlite3' ? '-version' : '--version'];
                $env = $mysql ? self::mysqlEnvironment('') : ($driver === 'pdo_pgsql' ? self::postgresEnvironment('') : []);
                $process = new Process([$client, ...$args], null, $env);
                $process->setTimeout(15);
                $process->disableOutput();
                $process->run();
                if (!$process->isSuccessful()) {
                    throw new \RuntimeException();
                }
            } catch (\Throwable) {
                // Client names are fixed above; never include PATH, output or DSN.
                throw WorkspaceDiagnostic::error('database_client_unavailable', ['%client%'=>$client]);
            }
        }
    }

    public static function assertPostgresEnvironment(): void
    {
        foreach (self::POSTGRES_ROUTING as $name) {
            // Check every source conservatively; Process may inherit $_ENV.
            foreach ([getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null] as $value) {
                if ($value !== null && $value !== false && $value !== '') {
                    throw WorkspaceDatabaseEnvironment::error('client_routing_unsupported');
                }
            }
        }
    }

    /** @return array<string, false|string> */
    public static function postgresEnvironment(string $password): array
    {
        return ['PGPASSWORD' => $password] + array_fill_keys(self::POSTGRES_ROUTING, false);
    }

    /** @return list<string> */
    public static function mysqlTransport(string $host): array
    {
        if (strtolower($host) !== 'localhost' || PHP_OS_FAMILY === 'Windows') {
            return ['--protocol=TCP'];
        }

        // PDO MySQL uses a Unix socket for localhost. Do not silently force
        // TCP or assume the native client has the same compiled socket path.
        try {
            $process = new Process([PhpCliExecutableResolver::resolve(), '-r',
                'echo (string) ini_get("pdo_mysql.default_socket");']);
            $process->setTimeout(10);
            $process->run();
            $socket = $process->getOutput();
            if (!$process->isSuccessful() || !str_starts_with($socket, '/')
                || str_contains($socket, "\0") || preg_match('/[\x00-\x1f\x7f]/', $socket)) {
                throw new \RuntimeException();
            }
            return ['--protocol=SOCKET', '--socket='.$socket];
        } catch (\Throwable) {
            throw WorkspaceDatabaseEnvironment::error('client_routing_unsupported');
        }
    }

    /**
     * --no-defaults must be the first option. Oracle MySQL also reads login
     * paths unless explicitly disabled; MariaDB clients do not use that file.
     * Qualify the actual executable rather than assume a client brand.
     *
     * @return list<string>
     */
    public static function mysqlClientOptions(string $client): array
    {
        try {
            $process = new Process([$client, '--no-defaults', '--help'], null, self::mysqlEnvironment(''));
            $process->setTimeout(15);
            $process->run();
            if (!$process->isSuccessful()) {
                throw new \RuntimeException();
            }
            $help = $process->getOutput();
            $options = ['--no-defaults'];
            if (str_contains($help, '--no-login-paths')) {
                $options[] = '--no-login-paths';
            } else {
                $version = new Process([$client, '--no-defaults', '--version'], null, self::mysqlEnvironment(''));
                $version->setTimeout(15);
                $version->run();
                $banner = $version->getOutput();
                // MySQL 8.0's my_default_get_login_file() returns false for
                // an explicitly empty MYSQL_TEST_LOGIN_FILE. Unlike unsetting
                // it, this prevents falling back to HOME/.mylogin.cnf.
                // MariaDB does not read MySQL's encrypted login file.
                if (!$version->isSuccessful() || (!preg_match('/MariaDB/i', $banner)
                    && !preg_match('/\bVer\s+8\.0\.\d+\b/i', $banner))) {
                    throw new \RuntimeException();
                }
            }
            if ($client === 'mysqldump' && str_contains($help, '--column-statistics')) {
                $options[] = '--column-statistics=0';
            }
            return $options;
        } catch (\Throwable) {
            throw WorkspaceDatabaseEnvironment::error('client_routing_unsupported');
        }
    }

    /** @return array<string, false|string> */
    public static function mysqlEnvironment(string $password): array
    {
        return [
            'MYSQL_PWD' => $password,
            'MYSQL_HOST' => false,
            'MYSQL_TCP_PORT' => false,
            'MYSQL_UNIX_PORT' => false,
            'MYSQL_GROUP_SUFFIX' => false,
            // Explicit empty value, not false (which would unset it).
            'MYSQL_TEST_LOGIN_FILE' => '',
            'MARIADB_GROUP_SUFFIX' => false,
        ];
    }
}
