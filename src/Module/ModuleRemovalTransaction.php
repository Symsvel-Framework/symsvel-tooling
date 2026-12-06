<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Module;

/**
 * Coordinates a destructive module operation behind a durable SQL backup.
 * The caller supplies the module-owned tables and the removal operation.
 * Never deletes the backup when rollback or verification fails.
 */
final class ModuleRemovalTransaction
{
    public function __construct(private readonly ModuleTableBackup $backups = new ModuleTableBackup())
    {
    }

    /**
     * @param list<string> $tables
     * @param callable():void $remove
     */
    public function run(string $workspace, string $databaseUrl, array $tables, callable $remove): void
    {
        $directory = rtrim($workspace, '/').'/.symsvel';
        if (is_link($directory)) {
            throw new \RuntimeException('Symlinked recovery directory refused.');
        }
        $journal = $directory.'/module-removal-recovery.json';
        if (file_exists($journal) || is_link($journal)
            || file_exists($directory.'/migration-recovery.json') || is_link($directory.'/migration-recovery.json')) {
            throw new \RuntimeException('Pending recovery: removal blocked.');
        }
        if ($tables === []) {
            throw new \InvalidArgumentException('SQL transaction without tables: use non-SQL removal after checking dependencies.');
        }
        $backup = $this->backups->create($workspace, $databaseUrl, $tables);
        $digest = hash_file('sha256', $backup['path']);
        if (!is_string($digest)) {
            throw new \RuntimeException('Backup fingerprint unavailable.');
        }
        try {
            $this->write($journal, [
                'schema' => 1,
                'state' => 'prepared',
                'backup' => $backup,
                'sha256' => $digest,
            ]);
        } catch (\Throwable $failure) {
            // Nothing has touched the database yet.
            @unlink($backup['path']);
            throw $failure;
        }

        try {
            $this->write($journal, [
                'schema' => 1,
                'state' => 'removing',
                'backup' => $backup,
                'sha256' => $digest,
            ]);
            $remove();
        } catch (\Throwable $failure) {
            // The backup is the recovery boundary even if DDL was committed.
            $this->write($journal, [
                'schema' => 1,
                'state' => 'restore_required',
                'backup' => $backup,
                'sha256' => $digest,
            ]);
            try {
                $this->restore($workspace, $databaseUrl);
            } catch (\Throwable $restoreFailure) {
                throw new \RuntimeException(
                    'Removal failed and SQL restoration incomplete: '.$restoreFailure->getMessage().'. Journal and backup retained: '.$journal,
                    0,
                    $failure,
                );
            }
            throw new \RuntimeException(
                'Removal failed: SQL restored, file and receipt verification still required: '.$journal,
                0,
                $failure,
            );
        }

        // The caller's operation has fully succeeded. Keep the backup if
        // journal cleanup fails, so an operator can resolve the state.
        $this->write($journal, [
            'schema' => 1,
            'state' => 'committed',
            'backup' => $backup,
            'sha256' => $digest,
        ]);
        // Keep the committed journal if backup cleanup fails: otherwise a
        // leftover sensitive SQL dump becomes invisible to recovery tooling.
        if (!unlink($backup['path'])) {
            throw new \RuntimeException('Removal complete, unable to clean up backup. Journal retained: '.$journal);
        }
        if (!unlink($journal)) {
            throw new \RuntimeException('Removal complete, unable to clean up journal.');
        }
    }

    /**
     * Explicit recovery only: restoration may overwrite existing tables.
     * The operator must ensure module files and Doctrine receipts are restored.
     */
    public function restore(string $workspace, string $databaseUrl): void
    {
        $directory = rtrim($workspace, '/').'/.symsvel';
        if (is_link($directory)) {
            throw new \RuntimeException('Symlinked recovery directory refused.');
        }
        $journal = $directory.'/module-removal-recovery.json';
        if (!is_file($journal) || is_link($journal)) {
            throw new \RuntimeException('Removal journal not found.');
        }
        $data = json_decode((string) file_get_contents($journal), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data) || ($data['schema'] ?? null) !== 1
            || !in_array($data['state'] ?? null, ['restore_required', 'restoring'], true)
            || !is_array($data['backup'] ?? null)
            || !is_string($data['sha256'] ?? null)
            || !preg_match('/^[a-f0-9]{64}$/D', $data['sha256'])) {
            throw new \RuntimeException('Invalid journal or restoration not authorized.');
        }
        $backup = $data['backup'];
        // A recovery journal is data, not authority to read arbitrary files.
        // Only dumps created inside this workspace's recovery directory qualify.
        if (!is_string($backup['path'] ?? null)
            || !preg_match('/^\\.module-backup-[A-Za-z0-9]+$/D', basename($backup['path']))
            || realpath(dirname($backup['path'])) !== realpath($directory)) {
            throw new \RuntimeException('Backup path outside recovery directory.');
        }
        if (!isset($backup['path'], $backup['driver'], $backup['tables'])
            || !is_string($backup['path']) || !is_string($backup['driver']) || !is_array($backup['tables'])
            || !is_file($backup['path']) || is_link($backup['path'])
            || !hash_equals($data['sha256'], (string) hash_file('sha256', $backup['path']))) {
            throw new \RuntimeException('Missing or altered backup.');
        }
        $this->write($journal, array_replace($data, ['state' => 'restoring']));
        $this->backups->restore($databaseUrl, $backup);
        // Retain both artifacts after SQL restore. Other removal steps (files,
        // Composer and migration receipts) still need consistency checks.
        $this->write($journal, array_replace($data, ['state' => 'sql_restored']));
    }

    /** @param array<string, mixed> $data */
    private function write(string $path, array $data): void
    {
        $temporary = tempnam(dirname($path), '.removal-journal-');
        if ($temporary === false) {
            throw new \RuntimeException('Unable to create journal.');
        }
        try {
            $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (file_put_contents($temporary, $json."\n") === false || !rename($temporary, $path)) {
                throw new \RuntimeException('Unable to publish journal.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
