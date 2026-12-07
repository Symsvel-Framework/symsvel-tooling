<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Update;

/**
 * Persistent operator evidence, owned by a single Composer checkpoint.
 * Never authorizes an automatic retry of a potentially partial SQL restore.
 */
final class WorkspaceDatabaseRecoveryJournal
{
    private array $data;

    public function __construct(private readonly string $directory, string $guardId, array $target)
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $guardId)) {
            throw WorkspaceDatabaseEnvironment::error('recovery_evidence_failed');
        }
        $this->data = [
            'schema' => 1,
            'transaction' => $guardId,
            'target' => $target,
            'state' => 'capturing',
            'checkpoint' => null,
        ];
        $this->publish();
    }

    /** @param array{driver:string,path:string,identity?:list<string>,integrity?:array{sha3:string,user_version:string,application_id:string}} $checkpoint */
    public function captured(array $checkpoint): void
    {
        $path = $checkpoint['path'];
        $this->assertArchivePath($path);
        $hash = hash_file('sha256', $path);
        if ($hash === false) {
            throw WorkspaceDatabaseEnvironment::error('recovery_evidence_failed');
        }
        $this->data['checkpoint'] = [
            'file' => basename($path),
            'driver' => $checkpoint['driver'],
            'sha256' => $hash,
            'identity' => $checkpoint['identity'] ?? null,
            'integrity' => $checkpoint['integrity'] ?? null,
        ];
        $this->transition('capturing', 'captured');
    }

    /** @param array{driver:string,path:string,identity?:list<string>,integrity?:array{sha3:string,user_version:string,application_id:string}} $checkpoint */
    public function beforeRestore(array $checkpoint): void
    {
        $this->assertArchivePath($checkpoint['path']);
        $saved = $this->data['checkpoint'];
        if (!is_array($saved) || $saved['file'] !== basename($checkpoint['path'])
            || $saved['driver'] !== $checkpoint['driver']
            || $saved['identity'] !== ($checkpoint['identity'] ?? null)
            || $saved['integrity'] !== ($checkpoint['integrity'] ?? null)
            || hash_file('sha256', $checkpoint['path']) !== $saved['sha256']) {
            throw WorkspaceDatabaseEnvironment::error('recovery_archive_changed');
        }
        // Persist uncertainty before invoking a destructive SQL client.
        $this->transition('captured', 'restoring');
    }

    public function databaseRestored(): void
    {
        $this->transition('restoring', 'database_restored');
    }

    public function workspaceRestored(): void
    {
        $this->transition('database_restored', 'workspace_restored');
    }

    public function committed(): void
    {
        $this->transition('captured', 'committed');
    }

    /** Refuse deferred cleanup of an unresolved or malformed database journal. */
    public static function assertCleanupAllowed(string $directory): void
    {
        $path = $directory.'/database-recovery.json';
        clearstatcache(true, $path);
        if (!file_exists($path) && !is_link($path)) {
            return; // A legacy or non-database checkpoint.
        }
        try {
            $stat = @lstat($path);
            if (is_link($path) || !is_file($path) || $stat === false || $stat['nlink'] > 1
                || $stat['size'] <= 0 || $stat['size'] > 65536) {
                throw new \RuntimeException();
            }
            $data = json_decode((string) file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($data) || ($data['schema'] ?? null) !== 1
                || !is_string($data['transaction'] ?? null)
                || !preg_match('/^[a-f0-9]{32}$/D', $data['transaction'])
                || !in_array($data['state'] ?? null, ['workspace_restored', 'committed'], true)) {
                throw new \RuntimeException();
            }
        } catch (\Throwable) {
            throw WorkspaceDatabaseEnvironment::error('recovery_cleanup_pending');
        }
    }

    private function transition(string $expected, string $next): void
    {
        if ($this->data['state'] !== $expected) {
            throw WorkspaceDatabaseEnvironment::error('recovery_evidence_failed');
        }
        $this->data['state'] = $next;
        $this->publish();
    }

    private function assertArchivePath(string $path): void
    {
        clearstatcache(true);
        $stat = @lstat($path);
        if (dirname($path) !== $this->directory || !preg_match('/^\.database-[A-Za-z0-9._-]+$/D', basename($path))
            || is_link($path) || !is_file($path) || $stat === false || $stat['nlink'] > 1 || $stat['size'] === 0) {
            throw WorkspaceDatabaseEnvironment::error('recovery_archive_changed');
        }
    }

    private function publish(): void
    {
        clearstatcache(true);
        $directory = realpath($this->directory);
        if ($directory === false || is_link($this->directory) || is_link(dirname($this->directory))
            || !is_dir($directory) || basename(dirname($directory)) !== 'transactions') {
            throw WorkspaceDatabaseEnvironment::error('recovery_evidence_failed');
        }
        $path = $directory.'/database-recovery.json';
        $stat = @lstat($path);
        if (is_link($path) || ($stat !== false && (!is_file($path) || $stat['nlink'] > 1))) {
            throw WorkspaceDatabaseEnvironment::error('recovery_evidence_failed');
        }
        $temp = @tempnam($directory, '.database-evidence-');
        if ($temp === false) {
            throw WorkspaceDatabaseEnvironment::error('recovery_evidence_failed');
        }
        try {
            $json = json_encode($this->data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
            if (!@chmod($temp, 0600) || file_put_contents($temp, $json) !== strlen($json)) {
                throw WorkspaceDatabaseEnvironment::error('recovery_evidence_failed');
            }
            $handle = @fopen($temp, 'r+b');
            if ($handle === false) {
                throw WorkspaceDatabaseEnvironment::error('recovery_evidence_failed');
            }
            try {
                if (!fflush($handle) || !fsync($handle)) {
                    throw WorkspaceDatabaseEnvironment::error('recovery_evidence_failed');
                }
            } finally {
                fclose($handle);
            }
            if (!@rename($temp, $path)) {
                throw WorkspaceDatabaseEnvironment::error('recovery_evidence_failed');
            }
        } finally {
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
    }
}
