<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Update;

use Symfony\Component\Process\Process;

/**
 * Read-only, conservative instance fingerprint. This is not a globally
 * unique server identifier or a guarantee against a proxy changing routes.
 */
final class WorkspaceSqlIdentity
{
    public static function query(string $driver): string
    {
        return match ($driver) {
            'postgresql', 'pdo_pgsql' => "SELECT json_build_array(current_database(), COALESCE(inet_server_addr()::text, ''), COALESCE(inet_server_port(), 0), EXTRACT(EPOCH FROM pg_postmaster_start_time())::text)::text",
            'mysql', 'mariadb', 'pdo_mysql' => 'SELECT JSON_ARRAY(DATABASE(), @@hostname, @@port, @@server_id, @@version)',
            default => throw WorkspaceDatabaseEnvironment::error('identity_unavailable'),
        };
    }

    /** @return list<string> */
    public static function decode(string $result): array
    {
        try {
            $values = json_decode(trim($result), true, 8, JSON_THROW_ON_ERROR);
            if (!is_array($values) || !array_is_list($values) || !in_array(count($values), [4, 5], true)) {
                throw new \RuntimeException();
            }
            foreach ($values as $value) {
                if (!is_string($value) && !is_int($value)) {
                    throw new \RuntimeException();
                }
            }
            $values = array_map(static fn (string|int $value): string => (string) $value, $values);
            if ($values[0] === '' || $values[count($values) - 1] === '') {
                throw new \RuntimeException();
            }
            return $values;
        } catch (\Throwable) {
            throw WorkspaceDatabaseEnvironment::error('identity_unavailable');
        }
    }

    /** @param list<string> $expected @param list<string> $actual */
    public static function assertMatches(array $expected, array $actual, bool $sameDatabase = true): void
    {
        if ($expected === [] || $actual === [] || ($sameDatabase ? $expected !== $actual : array_slice($expected, 1) !== array_slice($actual, 1))) {
            throw WorkspaceDatabaseEnvironment::error('identity_mismatch');
        }
    }

    /** @param list<string> $command @param array<string,string|false> $environment @return list<string> */
    public static function readClient(array $command, array $environment): array
    {
        try {
            $process = new Process($command, null, $environment);
            $process->setTimeout(30);
            $process->run();
            if (!$process->isSuccessful()) {
                throw new \RuntimeException();
            }
            return self::decode($process->getOutput());
        } catch (\Throwable) {
            // SQL client stderr can reveal private connection details.
            throw WorkspaceDatabaseEnvironment::error('identity_unavailable');
        }
    }
}
