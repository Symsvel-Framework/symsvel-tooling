<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Update;

use Symfony\Component\Process\Process;

/**
 * Native logical fingerprint of the SQLite archive/restored database.
 * This intentionally compares logical contents, not mutable page headers,
 * journal mode, or the physical byte layout of a SQLite file.
 */
final class WorkspaceSqliteIntegrity
{
    /** @return array{sha3:string,user_version:string,application_id:string} */
    public static function fingerprint(string $path): array
    {
        $init = @tempnam(sys_get_temp_dir(), 'symsvel-sqlite-init-');
        if ($init === false) {
            throw WorkspaceDatabaseEnvironment::error('sqlite_integrity_failed');
        }
        try {
            if (is_link($path) || !is_file($path) || !is_readable($path)) {
                throw new \RuntimeException();
            }
            // An empty init file bypasses ~/.sqliterc, including output
            // formatting or arbitrary commands. The database is read-only.
            $process = new Process(['sqlite3', '-batch', '-bail', '-readonly',
                '-init', $init, $path, 'PRAGMA integrity_check;',
                'PRAGMA user_version;', 'PRAGMA application_id;', '.sha3sum --sha3-256 --schema']);
            $process->setTimeout(900);
            $process->run();
            $lines = preg_split('/\r?\n/', trim($process->getOutput()));
            if (!$process->isSuccessful() || $lines === false || count($lines) !== 4
                || $lines[0] !== 'ok' || !preg_match('/^-?[0-9]+$/D', $lines[1])
                || !preg_match('/^-?[0-9]+$/D', $lines[2])
                || !preg_match('/^[a-f0-9]{64}$/Di', $lines[3])) {
                throw new \RuntimeException();
            }
            return ['sha3'=>strtolower($lines[3]), 'user_version'=>$lines[1], 'application_id'=>$lines[2]];
        } catch (\Throwable) {
            // Integrity diagnostics may contain private table names or values.
            throw WorkspaceDatabaseEnvironment::error('sqlite_integrity_failed');
        } finally {
            @unlink($init);
        }
    }

    /** @param array<string,string> $expected @param array<string,string> $actual */
    public static function assertMatches(array $expected, array $actual): void
    {
        if ($expected !== $actual) {
            throw WorkspaceDatabaseEnvironment::error('sqlite_integrity_mismatch');
        }
    }
}
