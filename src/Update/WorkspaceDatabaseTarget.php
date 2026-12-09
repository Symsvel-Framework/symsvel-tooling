<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Update;

use Doctrine\DBAL\Tools\DsnParser;

/**
 * Supported database target, with an immutable child environment.
 * DBAL parses the native DSN. Only options understood by the checkpoint
 * client are accepted. The kernel probe compares connection parameters;
 * physical-server identity is a separate qualification.
 */
final class WorkspaceDatabaseTarget
{
    private function __construct(
        #[\SensitiveParameter] private readonly string $url,
        #[\SensitiveParameter] private readonly string $checkpointUrl,
        #[\SensitiveParameter] private readonly array $params,
    ) {}

    public static function fromUrl(#[\SensitiveParameter] string $url, ?string $backend = null): self
    {
        if (str_starts_with($url, 'sqlite://')) {
            return self::sqlite($url, $backend);
        }
        try {
            $parts = parse_url($url);
            if ($parts === false || !isset($parts['scheme'], $parts['host'], $parts['user'], $parts['path'])
                || isset($parts['fragment']) || str_contains($url, "\0")
                || !in_array($parts['scheme'], ['postgresql', 'postgres', 'pgsql', 'mysql'], true)) {
                throw new \RuntimeException();
            }
            // DBAL permits query parameters to overwrite driver/host/dbname.
            // Neither native SQL client currently reproduces arbitrary options.
            // Use the parser's decoded parameters, not a second DSN grammar.
            $parser = new DsnParser([
                'postgres' => 'pdo_pgsql', 'postgresql' => 'pdo_pgsql',
                'pgsql' => 'pdo_pgsql', 'mysql' => 'pdo_mysql',
            ]);
            $params = $parser->parse($url);
            $keys = ['driver', 'host', 'port', 'user', 'password', 'dbname', 'serverVersion', 'charset'];
            if (array_diff(array_keys($params), $keys) !== []) {
                throw new \RuntimeException();
            }
            $query = [];
            parse_str(rawurldecode($parts['query'] ?? ''), $query);
            if (array_diff(array_keys($query), ['serverVersion', 'charset']) !== []) {
                throw new \RuntimeException();
            }
            $host = $params['host'] ?? null;
            $name = $params['dbname'] ?? null;
            $user = $params['user'] ?? null;
            $password = $params['password'] ?? '';
            $driver = $params['driver'] ?? null;
            $port = $params['port'] ?? ($driver === 'pdo_pgsql' ? 5432 : 3306);
            if (!is_string($host) || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9.-]*$/D', $host)
                || !is_string($name) || !preg_match('/^[a-zA-Z0-9_-]+$/D', $name)
                || !is_string($user) || $user === '' || !is_string($password)
                || !is_int($port) || $port < 1 || $port > 65535
                || !in_array($driver, ['pdo_pgsql', 'pdo_mysql'], true)) {
                throw new \RuntimeException();
            }
            if ($driver === 'pdo_pgsql' && in_array(strtolower($name), ['postgres', 'template0', 'template1'], true)
                || $driver === 'pdo_mysql' && in_array(strtolower($name), ['mysql', 'information_schema', 'performance_schema', 'sys'], true)) {
                throw new \RuntimeException();
            }
            // Avoid placeholders and controls in connection fields. Kernel
            // placeholder expansion in arbitrary network DSNs is unsupported.
            foreach ([$host, $name, $user, $password] as $value) {
                if (preg_match('/[\x00-\x1f\x7f]/', $value) || preg_match('/%[a-zA-Z0-9_.-]+%/', $value)) {
                    throw new \RuntimeException();
                }
            }
            foreach (['serverVersion', 'charset'] as $option) {
                if (isset($params[$option]) && (!is_string($params[$option]) || !preg_match('/^[a-zA-Z0-9_.-]+$/D', $params[$option]))) {
                    throw new \RuntimeException();
                }
            }
            if ($driver === 'pdo_pgsql') {
                WorkspaceSqlClientRouting::assertPostgresEnvironment();
            }
            $scheme = $driver === 'pdo_pgsql' ? 'postgresql' : 'mysql';
            $credentials = rawurlencode($user).':'.rawurlencode($password);
            $checkpoint = sprintf('%s://%s@%s:%d/%s', $scheme, $credentials, $host, $port, rawurlencode($name));
            $params['port'] = $port;
            return new self($url, $checkpoint, $params);
        } catch (\Throwable) {
            // Malformed DSNs can expose credentials in exception messages.
            throw WorkspaceDatabaseEnvironment::error('unsupported_target');
        }
    }

    private static function sqlite(#[\SensitiveParameter] string $url, ?string $backend): self
    {
        try {
            if ($backend === null || str_contains($url, '?') || str_contains($url, '#') || str_contains($url, "\0")) {
                throw new \RuntimeException();
            }
            $backend = str_replace('\\', '/', realpath($backend) ?: '');
            if ($backend === '') {
                throw new \RuntimeException();
            }
            $expanded = str_replace('%kernel.project_dir%', $backend, $url);
            $params = (new DsnParser(['sqlite' => 'pdo_sqlite']))->parse($expanded);
            $path = $params['path'] ?? null;
            if (($params['driver'] ?? null) !== 'pdo_sqlite' || !is_string($path)
                || ($params['host'] ?? 'localhost') !== 'localhost' || !empty($params['memory'])
                || array_diff(array_keys($params), ['driver', 'host', 'path']) !== []) {
                throw new \RuntimeException();
            }
            $path = str_replace('\\', '/', $path);
            if ($path === '' || preg_match('/[\x00-\x1f\x7f]/', $path)
                || preg_match('~(?:^|/)\.\.(?:/|$)~', $path)
                || preg_match('/%[a-zA-Z0-9_.-]+%/', $path)) {
                throw new \RuntimeException();
            }
            if (!str_starts_with($path, '/') && !preg_match('~^[A-Za-z]:/~', $path)) {
                $path = $backend.'/'.$path;
            }
            if (is_link($path) || !is_file($path)) {
                throw new \RuntimeException();
            }
            $canonical = str_replace('\\', '/', realpath($path) ?: '');
            if ($canonical === '' || !is_readable($canonical)) {
                throw new \RuntimeException();
            }
            foreach ([$backend.'/vendor', $backend.'/var/cache', $backend.'/var/log', $backend.'/.git',
                $backend.'/.symsvel', dirname($backend).'/.symsvel', dirname($backend).'/bo',
                dirname($backend).'/app', dirname($backend).'/front'] as $root) {
                if ($canonical === $root || str_starts_with($canonical, $root.'/')) {
                    throw new \RuntimeException();
                }
            }
            self::assertSqliteFiles($canonical);
            $encoded = str_replace(['%2F', '%3A'], ['/', ':'], rawurlencode($canonical));
            // Doctrine uses four slashes for absolute Unix paths. The
            // historical backup API accepts a three-slash absolute Unix path.
            $childUrl = 'sqlite:///'.$encoded;
            $checkpoint = str_starts_with($canonical, '/') ? 'sqlite://'.$encoded : 'sqlite:///'.$encoded;
            return new self($childUrl, $checkpoint, ['driver' => 'pdo_sqlite', 'path' => $canonical]);
        } catch (\Throwable) {
            throw WorkspaceDatabaseEnvironment::error('unsupported_target');
        }
    }

    /** @return list<string> Exact paths owned by the native SQLite backup. */
    public function databaseFiles(): array
    {
        if ($this->params['driver'] !== 'pdo_sqlite') {
            return [];
        }
        $path = $this->params['path'];
        return [$path, $path.'-wal', $path.'-shm', $path.'-journal'];
    }

    public function assertSafeFiles(): void
    {
        if ($this->params['driver'] === 'pdo_sqlite') {
            self::assertSqliteFiles($this->params['path']);
        }
    }

    private static function assertSqliteFiles(string $path): void
    {
        clearstatcache(true);
        if (!is_file($path) || str_replace('\\', '/', realpath($path) ?: '') !== $path) {
            throw WorkspaceDatabaseEnvironment::error('unsupported_target');
        }
        foreach ([$path, $path.'-wal', $path.'-shm', $path.'-journal'] as $file) {
            if (is_link($file)) {
                throw WorkspaceDatabaseEnvironment::error('unsupported_target');
            }
            if (file_exists($file)) {
                $stat = @lstat($file);
                if (!is_file($file) || $stat === false || $stat['nlink'] > 1) {
                    throw WorkspaceDatabaseEnvironment::error('unsupported_target');
                }
            }
        }
    }

    /** @return array{APP_ENV: string, DATABASE_URL: string} */
    public function childEnvironment(): array
    {
        return ['APP_ENV' => 'dev', 'DATABASE_URL' => $this->url];
    }

    /** Operator evidence deliberately excludes credentials and the original DSN. */
    public function recoveryTarget(): array
    {
        if ($this->params['driver'] === 'pdo_sqlite') {
            return ['driver' => 'pdo_sqlite', 'path' => $this->params['path']];
        }
        return array_intersect_key($this->params, array_flip(['driver', 'host', 'port', 'dbname']));
    }

    public function checkpointUrl(): string
    {
        return $this->checkpointUrl;
    }

    /**
     * Compare the native connection parameters without opening a connection.
     * Called by the kernel qualification step; neither the params nor the URL
     * should be exposed to progress output or exceptions.
     */
    public function assertConnectionParameters(#[\SensitiveParameter] array $actual): void
    {
        foreach (['driverClass', 'wrapperClass', 'primary', 'replica', 'unix_socket', 'hostaddr', 'service', 'dbname_suffix', 'pdo'] as $key) {
            if (isset($actual[$key]) && $actual[$key] !== '' && $actual[$key] !== []) {
                throw WorkspaceDatabaseEnvironment::error('unsupported_target');
            }
        }
        if (!empty($actual['driverOptions'])) {
            throw WorkspaceDatabaseEnvironment::error('unsupported_target');
        }
        if ($this->params['driver'] === 'pdo_sqlite') {
            $path = $actual['path'] ?? null;
            if (($actual['driver'] ?? null) !== 'pdo_sqlite' || !empty($actual['memory'])
                || !is_string($path) || str_replace('\\', '/', realpath($path) ?: '') !== $this->params['path']) {
                throw WorkspaceDatabaseEnvironment::error('checkpoint_mismatch');
            }
            $this->assertSafeFiles();
            return;
        }
        foreach (['driver', 'host', 'dbname', 'user'] as $key) {
            if (($actual[$key] ?? null) !== ($this->params[$key] ?? null)) {
                throw WorkspaceDatabaseEnvironment::error('checkpoint_mismatch');
            }
        }
        if ((int) ($actual['port'] ?? ($this->params['driver'] === 'pdo_pgsql' ? 5432 : 3306)) !== $this->params['port']
            || ($actual['password'] ?? '') !== ($this->params['password'] ?? '')) {
            throw WorkspaceDatabaseEnvironment::error('checkpoint_mismatch');
        }
        foreach (['sslmode', 'sslrootcert', 'sslcert', 'sslkey', 'options'] as $key) {
            if (!empty($actual[$key])) {
                throw WorkspaceDatabaseEnvironment::error('unsupported_target');
            }
        }
    }
}
