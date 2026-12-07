<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Update;

use Symfony\Component\Process\Process;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;

/**
 * Whole-database checkpoint for workspace updates.
 * Unlike module table backups, this covers all tables and schema objects.
 * Backups are retained until the transaction coordinator discards them.
 */
final class WorkspaceDatabaseBackup
{
    public function __construct(private readonly bool $strictDevelopmentRouting = false) {}

    /** @return array{driver: string, path: string, identity?: list<string>, integrity?: array<string,string>} */
    public function capture(string $backend, string $databaseUrl, ?array $expectedIdentity = null, ?string $transactionDirectory = null): array
    {
        $parts = $this->parse($databaseUrl);
        $driver = $this->driver($parts);
        $identity = $this->strictDevelopmentRouting ? $this->readIdentity($parts, $driver) : null;
        if ($expectedIdentity !== null) {
            WorkspaceSqlIdentity::assertMatches($expectedIdentity, $identity ?? []);
        }
        $networkIntegrity = $identity === null ? null : $this->networkIntegrity($parts, $driver);
        $directory = rtrim($backend, '/').'/.symsvel/transactions';
        if (is_link($directory) || (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory))) {
            throw new \RuntimeException('Database transaction directory inaccessible.');
        }
        if ($transactionDirectory !== null) {
            $root = realpath($directory);
            $actual = realpath($transactionDirectory);
            if ($root === false || $actual === false || dirname($actual) !== $root
                || is_link($transactionDirectory) || !preg_match('/^[a-f0-9]{32}$/D', basename($actual))) {
                throw WorkspaceDatabaseEnvironment::error('recovery_evidence_failed');
            }
            $directory = $actual;
        }
        $path = tempnam($directory, '.database-');
        if ($path === false) {
            throw new \RuntimeException('Unable to create database checkpoint.');
        }
        chmod($path, 0600);
        try {
            if ($driver === 'sqlite') {
                $this->run(['sqlite3', $this->sqlitePath($parts), '.backup '.$this->sqliteShellPath($path)]);
            } elseif ($driver === 'postgresql') {
                [$connection, $env] = $this->postgresConnection($parts);
                $this->run(['pg_dump', '--format=custom', '--no-owner', '--no-acl', '--file='.$path, ...$connection], $env);
            } elseif ($driver === 'mysql' || $driver === 'mariadb') {
                [$connection, $env, $database] = $this->mysqlConnection($parts);
                $this->assertRestorableMysqlDatabase($database);
                $this->run([
                    'mysqldump', ...($this->strictDevelopmentRouting ? WorkspaceSqlClientRouting::mysqlClientOptions('mysqldump') : []),
                    '--single-transaction', '--routines', '--events',
                    '--triggers', '--hex-blob', '--no-tablespaces',
                    '--add-drop-database', '--databases', $database,
                    '--result-file='.$path, ...$connection,
                ], $env);
            } else {
                throw new \DomainException('Global backup not supported for '.$driver.'.');
            }
            if (!is_file($path) || filesize($path) === 0) {
                throw new \RuntimeException('Empty database checkpoint.');
            }
            $checkpoint = ['driver' => $driver, 'path' => $path];
            if ($this->strictDevelopmentRouting && $driver === 'sqlite') {
                $checkpoint['integrity'] = WorkspaceSqliteIntegrity::fingerprint($path);
            }
            if ($identity !== null) {
                WorkspaceSqlIdentity::assertMatches($identity, $this->readIdentity($parts, $driver) ?? []);
                $checkpoint['identity'] = $identity;
                WorkspaceNetworkIntegrity::assertMatches($networkIntegrity ?? [], $this->networkIntegrity($parts, $driver));
                $checkpoint['integrity'] = $networkIntegrity;
            }
            return $checkpoint;
        } catch (\Throwable $failure) {
            @unlink($path);
            throw $failure;
        }
    }

    /** @param array{driver: string, path: string, identity?: list<string>, integrity?: array<string,string>} $checkpoint */
    public function restore(string $databaseUrl, array $checkpoint): void
    {
        if (is_link($checkpoint['path']) || !is_file($checkpoint['path']) || filesize($checkpoint['path']) === 0) {
            throw new \RuntimeException('Missing database checkpoint: restoration refused.');
        }
        $parts = $this->parse($databaseUrl);
        $driver = $this->driver($parts);
        if ($driver !== $checkpoint['driver']) {
            throw new \RuntimeException('Database engine differs from checkpoint.');
        }
        $identity = null;
        if ($this->strictDevelopmentRouting && $driver !== 'sqlite') {
            $identity = $checkpoint['identity'] ?? [];
            if (!is_array($identity) || $identity === []) {
                throw WorkspaceDatabaseEnvironment::error('identity_unavailable');
            }
            WorkspaceSqlIdentity::assertMatches($identity, $this->readIdentity($parts, $driver) ?? []);
            $integrity = $checkpoint['integrity'] ?? null;
            if (!is_array($integrity) || !isset($integrity['catalog_sha256'], $integrity['rows_sha256'], $integrity['data_sha256'])) {
                throw WorkspaceDatabaseEnvironment::error('network_integrity_failed');
            }
        }
        if ($driver === 'sqlite') {
            $integrity = null;
            if ($this->strictDevelopmentRouting) {
                $integrity = $checkpoint['integrity'] ?? [];
                if (!is_array($integrity) || $integrity === []) {
                    throw WorkspaceDatabaseEnvironment::error('sqlite_integrity_failed');
                }
                WorkspaceSqliteIntegrity::assertMatches($integrity, WorkspaceSqliteIntegrity::fingerprint($checkpoint['path']));
            }
            $this->run(['sqlite3', $this->sqlitePath($parts), '.restore '.$this->sqliteShellPath($checkpoint['path'])]);
            if ($integrity !== null) {
                WorkspaceSqliteIntegrity::assertMatches($integrity, WorkspaceSqliteIntegrity::fingerprint($this->sqlitePath($parts)));
            }
        } elseif ($driver === 'postgresql') {
            // Restore at DATABASE level, not object level: --create --clean
            // drops the target database, including objects absent from the dump.
            // The maintenance connection must point to another database.
            [$connection, $env] = $this->postgresConnection($parts);
            $database = substr((string) end($connection), strlen('--dbname='));
            if (in_array($database, ['postgres', 'template0', 'template1'], true)) {
                throw new \DomainException('Destructive restoration of the maintenance database is forbidden.');
            }
            $archive = new Process(['pg_restore', '--list', $checkpoint['path']]);
            $archive->setTimeout(60);
            $archive->run();
            if (!$archive->isSuccessful() || !preg_match('/^;\\s*dbname:\\s*(.+)\\s*$/m', $archive->getOutput(), $matches)) {
                throw new \RuntimeException('Unreadable PostgreSQL archive or missing database name.');
            }
            if (trim($matches[1]) !== $database) {
                throw new \RuntimeException('Target database does not match the backed-up database.');
            }
            $maintenance = array_map(
                static fn (string $arg): string => str_starts_with($arg, '--dbname=') ? '--dbname=postgres' : $arg,
                $connection,
            );
            if ($identity !== null) {
                $maintenanceIdentity = $this->readIdentity($parts, $driver, true);
                WorkspaceSqlIdentity::assertMatches($identity, $maintenanceIdentity ?? [], false);
                if (($maintenanceIdentity[0] ?? null) !== 'postgres') {
                    throw WorkspaceDatabaseEnvironment::error('identity_mismatch');
                }
            }
            try {
                $this->run([
                    'pg_restore', '--exit-on-error', '--create', '--clean', '--if-exists',
                    '--no-owner', '--no-acl', ...$maintenance, $checkpoint['path'],
                ], $env);
            } catch (\RuntimeException $failure) {
                if (!$this->strictDevelopmentRouting && str_contains($failure->getMessage(), 'is being accessed by other users')) {
                    throw new \RuntimeException(
                        'PostgreSQL restoration blocked: an application is still using database '.
                        $database.'. Close its connections (for example, DbGate) before retrying '.
                        'recovery; the checkpoint is retained.',
                        0,
                        $failure,
                    );
                }
                throw $failure;
            }
        } elseif ($driver === 'mysql' || $driver === 'mariadb') {
            [$connection, $env, $database] = $this->mysqlConnection($parts);
            $this->assertRestorableMysqlDatabase($database);
            // A full-database dump is required: object-level imports would leave
            // tables created after the checkpoint behind.
            $dump = file_get_contents($checkpoint['path'], false, null, 0, 65536);
            if ($dump === false || !str_contains($dump, 'Current Database: `'.$database.'`')
                || !str_contains($dump, 'DROP DATABASE IF EXISTS `'.$database.'`')
                || !str_contains($dump, 'USE `'.$database.'`')) {
                throw new \RuntimeException('Invalid MySQL/MariaDB archive or different target database.');
            }
            $this->runWithInput(['mysql', ...($this->strictDevelopmentRouting ? WorkspaceSqlClientRouting::mysqlClientOptions('mysql') : []), ...$connection], $env, $checkpoint['path']);
        } else {
            throw new \DomainException('Global restoration not supported for '.$driver.'.');
        }
        if ($identity !== null) {
            WorkspaceSqlIdentity::assertMatches($identity, $this->readIdentity($parts, $driver) ?? []);
            WorkspaceNetworkIntegrity::assertMatches($checkpoint['integrity'], $this->networkIntegrity($parts, $driver));
        }
    }

    /** @return array{catalog_sha256:string,rows_sha256:string,data_sha256:string} */
    private function networkIntegrity(array $parts, string $driver): array
    {
        if ($driver === 'postgresql') {
            [$connection, $environment] = $this->postgresConnection($parts);
            $arguments = ['psql', '--no-psqlrc', '--no-align', '--tuples-only',
                '--no-password', '--set=ON_ERROR_STOP=1', ...$connection];
            $option = '--command=';
        } else {
            [$connection, $environment, $database] = $this->mysqlConnection($parts);
            $arguments = ['mysql', ...WorkspaceSqlClientRouting::mysqlClientOptions('mysql'),
                '--batch', '--raw', '--skip-column-names', '--quick', ...$connection, '--database='.$database];
            $option = '--execute=';
        }
        return WorkspaceNetworkIntegrity::fingerprint($driver, static function (string $sql) use ($arguments, $environment, $option): string {
            $process = new Process([...$arguments, $option.$sql], null, $environment);
            $process->setTimeout(900);
            $process->run();
            if (!$process->isSuccessful()) {
                throw WorkspaceDatabaseEnvironment::error('network_integrity_failed');
            }
            return $process->getOutput();
        }, static function (string $sql, callable $consume) use ($arguments, $environment, $option): void {
            $process = new Process([...$arguments, $option.$sql], null, $environment);
            $process->setTimeout(900);
            $process->disableOutput();
            try {
                // Do not throw from a Process pipe callback: drain the child
                // normally even if a malformed digest was detected.
                $invalid = false;
                $process->run(static function (string $type, string $chunk) use ($consume, &$invalid): bool {
                    if ($type === Process::OUT && !$invalid) {
                        try {
                            $consume($chunk);
                        } catch (\Throwable) {
                            $invalid = true;
                        }
                    }
                    return true;
                });
                if ($invalid || !$process->isSuccessful()) {
                    throw WorkspaceDatabaseEnvironment::error('network_integrity_failed');
                }
            } finally {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
        });
    }

    /** @return list<string>|null */
    private function readIdentity(array $parts, string $driver, bool $maintenance = false): ?array
    {
        if ($driver === 'sqlite') {
            return null;
        }
        $query = WorkspaceSqlIdentity::query($driver);
        if ($driver === 'postgresql') {
            [$connection, $env] = $this->postgresConnection($parts);
            if ($maintenance) {
                $connection = array_map(static fn (string $arg): string => str_starts_with($arg, '--dbname=') ? '--dbname=postgres' : $arg, $connection);
            }
            return WorkspaceSqlIdentity::readClient(['psql', '--no-psqlrc', '--no-align', '--tuples-only',
                '--no-password', '--set=ON_ERROR_STOP=1', ...$connection, '--command='.$query], $env);
        }
        [$connection, $env, $database] = $this->mysqlConnection($parts);
        return WorkspaceSqlIdentity::readClient(['mysql', ...WorkspaceSqlClientRouting::mysqlClientOptions('mysql'),
            '--batch', '--raw', '--skip-column-names', ...$connection, '--database='.$database, '--execute='.$query], $env);
    }

    /** @param array{driver: string, path: string, identity?: list<string>, integrity?: array<string,string>} $checkpoint */
    public function discard(array $checkpoint): void
    {
        if (is_file($checkpoint['path']) && !unlink($checkpoint['path'])) {
            throw new \RuntimeException('Unable to clean up database checkpoint.');
        }
    }

    /** @return array<string, mixed> */
    private function parse(string $url): array
    {
        if (str_starts_with($url, 'sqlite:///')) {
            return ['scheme' => 'sqlite', 'path' => substr($url, strlen('sqlite://'))];
        }
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'])) {
            throw new \InvalidArgumentException('Invalid DATABASE_URL.');
        }
        return $parts;
    }

    /** @param array<string, mixed> $parts */
    private function driver(array $parts): string
    {
        return match (strtolower((string) $parts['scheme'])) {
            'postgres', 'pgsql', 'postgresql' => 'postgresql',
            'sqlite' => 'sqlite',
            'mysql' => 'mysql',
            'mariadb' => 'mariadb',
            default => throw new \DomainException('Unsupported database engine: '.$parts['scheme']),
        };
    }

    /** Quote a filename for the SQLite dot-command parser. */
    private function sqliteShellPath(string $path): string
    {
        return '"'.addcslashes($path, "\\\"\n\r\t").'"';
    }

    /** @param array<string, mixed> $parts */
    private function sqlitePath(array $parts): string
    {
        $path = rawurldecode((string) ($parts['path'] ?? ''));
        if (PHP_OS_FAMILY === 'Windows' && preg_match('~^/[A-Za-z]:/~', $path)) {
            $path = substr($path, 1);
        }
        if ($path === '' || $path === ':memory:' || $path === '/:memory:') {
            throw new \DomainException('In-memory SQLite cannot be backed up.');
        }
        return $path;
    }

    /**
     * @param array<string, mixed> $parts
     * @return array{list<string>, array<string, string|false>}
     */
    private function postgresConnection(array $parts): array
    {
        $arguments = [];
        foreach (['host' => '--host=', 'port' => '--port=', 'user' => '--username='] as $key => $flag) {
            if (isset($parts[$key])) {
                $arguments[] = $flag.rawurldecode((string) $parts[$key]);
            }
        }
        $database = ltrim(rawurldecode((string) ($parts['path'] ?? '')), '/');
        if ($database === '' || !preg_match('/^[A-Za-z0-9_-]+$/D', $database)) {
            throw new \InvalidArgumentException('Invalid PostgreSQL database name.');
        }
        $arguments[] = '--dbname='.$database;
        $env = isset($parts['pass']) ? ['PGPASSWORD' => rawurldecode((string) $parts['pass'])] : [];
        if ($this->strictDevelopmentRouting) {
            $env = WorkspaceSqlClientRouting::postgresEnvironment(rawurldecode((string) ($parts['pass'] ?? '')));
        }
        return [$arguments, $env];
    }

    /**
     * @param array<string, mixed> $parts
     * @return array{list<string>, array<string, string|false>, string}
     */
    private function mysqlConnection(array $parts): array
    {
        $arguments = [];
        foreach (['host' => '--host=', 'port' => '--port=', 'user' => '--user='] as $key => $flag) {
            if (isset($parts[$key])) {
                $arguments[] = $flag.rawurldecode((string) $parts[$key]);
            }
        }
        $database = ltrim(rawurldecode((string) ($parts['path'] ?? '')), '/');
        if ($database === '' || !preg_match('/^[A-Za-z0-9_-]+$/D', $database)) {
            throw new \InvalidArgumentException('Invalid MySQL/MariaDB database name.');
        }
        $env = isset($parts['pass']) ? ['MYSQL_PWD' => rawurldecode((string) $parts['pass'])] : [];
        if ($this->strictDevelopmentRouting) {
            $arguments = [...WorkspaceSqlClientRouting::mysqlTransport(rawurldecode((string) ($parts['host'] ?? ''))), ...$arguments];
            $env = WorkspaceSqlClientRouting::mysqlEnvironment(rawurldecode((string) ($parts['pass'] ?? '')));
        }

        return [$arguments, $env, $database];
    }

    private function assertRestorableMysqlDatabase(string $database): void
    {
        if (in_array(strtolower($database), ['mysql', 'information_schema', 'performance_schema', 'sys'], true)) {
            throw new \DomainException('Destructive restoration of the system database is forbidden.');
        }
    }

    /** @param list<string> $command
     *  @param array<string, string|false> $env
     */
    private function runWithInput(array $command, array $env, string $path): void
    {
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new \RuntimeException('Unable to read database checkpoint.');
        }
        try {
            $process = new Process($command, null, $env);
            $process->setInput($stream);
            $process->setTimeout(900);
            try {
                if ($this->strictDevelopmentRouting) {
                    $process->disableOutput();
                }
                $process->run();
            } catch (ProcessException $failure) {
                if ($this->strictDevelopmentRouting) {
                    throw WorkspaceDiagnostic::processFailure($command, null, true, $failure);
                }
                throw $failure;
            }
            if (!$process->isSuccessful()) {
                if ($this->strictDevelopmentRouting) {
                    throw WorkspaceDiagnostic::processFailure($command, $process->getExitCode(), true);
                }
                $diagnostic = trim($process->getErrorOutput());
                $diagnostic = preg_replace('/(?i)(password|passphrase)\\s*[:=]\\s*\\S+/', '$1=[REDACTED]', $diagnostic);
                throw new \RuntimeException(
                    'MySQL/MariaDB restoration failed (code '.$process->getExitCode().')'.
                    ($diagnostic !== '' ? ' : '.substr($diagnostic, 0, 1200) : '.'),
                );
            }
        } finally {
            fclose($stream);
        }
    }

    /** @param list<string> $command
     *  @param array<string, string|false> $env
     */
    private function run(array $command, array $env = []): void
    {
        $process = new Process($command, null, $env);
        $process->setTimeout(900);
        try {
            if ($this->strictDevelopmentRouting) {
                $process->disableOutput();
            }
            $process->run();
        } catch (ProcessException $failure) {
            if ($this->strictDevelopmentRouting) {
                throw WorkspaceDiagnostic::processFailure($command, null, true, $failure);
            }
            throw $failure;
        }
        if (!$process->isSuccessful()) {
            if ($this->strictDevelopmentRouting) {
                throw WorkspaceDiagnostic::processFailure($command, $process->getExitCode(), true);
            }
            // PostgreSQL diagnostics are essential for diagnosing version,
            // privilege and connection failures. Never include command args:
            // they can contain connection information.
            $diagnostic = trim($process->getErrorOutput());
            $diagnostic = preg_replace('/(?i)(password|passphrase)\\s*[:=]\\s*\\S+/', '$1=[REDACTED]', $diagnostic);
            throw new \RuntimeException(
                'Database checkpoint command failed (code '.$process->getExitCode().')'.
                ($diagnostic !== '' ? ' : '.substr($diagnostic, 0, 1200) : '.'),
            );
        }
    }
}
