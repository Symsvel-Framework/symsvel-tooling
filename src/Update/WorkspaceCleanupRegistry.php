<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Update;

use SymSvel\Tooling\Filesystem\NativeTreeRemoval;

/**
 * Deferred cleanup for successfully committed workspace updates only.
 * Failed rollback checkpoints must never be queued here.
 */
final class WorkspaceCleanupRegistry
{
    public function __construct(private readonly string $backend)
    {
    }

    /** @param list<string> $paths */
    public function enqueue(array $paths): void
    {
        $paths = array_values(array_unique(array_filter($paths, static fn (string $path): bool => $path !== '')));
        if ($paths === []) {
            return;
        }
        $this->withLock(function (array &$entries) use ($paths): void {
            foreach ($paths as $path) {
                $this->validatePath($path);
            }
            $entries[] = ['id' => bin2hex(random_bytes(12)), 'created_at' => gmdate('c'), 'paths' => $paths];
        });
    }

    /** @return array{removed: int, remaining: int, errors: list<string>} */
    public function cleanup(): array
    {
        $removed = 0;
        $errors = [];
        $remaining = $this->withLock(function (array &$entries) use (&$removed, &$errors): int {
            $pending = [];
            foreach ($entries as $entry) {
                $left = [];
                foreach ($entry['paths'] as $path) {
                    try {
                        $this->validatePath($path);
                        // The registry is the authorization boundary: only
                        // committed checkpoints with validated names are removed.
                        // Use the same native cleanup as the other Tooling operations.
                        NativeTreeRemoval::remove($path);
                        clearstatcache(true, $path);
                        if (file_exists($path) || is_link($path)) {
                            throw new \RuntimeException('Incomplete cleanup: '.$path);
                        }
                        ++$removed;
                    } catch (\Throwable $failure) {
                        $left[] = $path;
                        $errors[] = $path.' : '.$failure->getMessage();
                    }
                }
                if ($left !== []) {
                    $entry['paths'] = $left;
                    $pending[] = $entry;
                }
            }
            $entries = $pending;
            return count($pending);
        });
        return ['removed' => $removed, 'remaining' => $remaining, 'errors' => $errors];
    }

    /** @template T @param callable(array<int, array<string, mixed>>&):T $callback @return T */
    private function withLock(callable $callback): mixed
    {
        $directory = $this->backend.'/.symsvel';
        if (is_link($directory)) {
            throw new \RuntimeException('Symlink refused for cleanup registry.');
        }
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cleanup registry inaccessible: '.$directory);
        }
        if (is_link($directory.'/cleanup.lock') || is_link($directory.'/cleanup-pending.json')) {
            throw new \RuntimeException('Symlink refused for cleanup registry files.');
        }
        $lock = fopen($directory.'/cleanup.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Cleanup lock unavailable.');
        }
        try {
            $file = $directory.'/cleanup-pending.json';
            $entries = is_file($file) ? json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR) : [];
            if (!is_array($entries) || !array_is_list($entries)) {
                throw new \RuntimeException('Invalid cleanup registry.');
            }
            $result = $callback($entries);
            $temp = tempnam($directory, '.cleanup-');
            if ($temp === false) {
                throw new \RuntimeException('Unable to prepare cleanup registry.');
            }
            try {
                if (file_put_contents($temp, json_encode($entries, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)) === false
                    || (is_dir($file) && !is_link($file)) || !rename($temp, $file)) {
                    throw new \RuntimeException('Unable to write cleanup registry atomically.');
                }
            } finally {
                if (is_file($temp)) {
                    unlink($temp);
                }
            }
            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function validatePath(string $path): void
    {
        $backend = realpath($this->backend);
        if ($backend === false) {
            throw new \RuntimeException('Backend not found.');
        }
        $base = $backend.'/.symsvel/transactions';
        $path = str_replace(DIRECTORY_SEPARATOR, '/', $path);
        $base = str_replace(DIRECTORY_SEPARATOR, '/', $base);
        if (!str_starts_with($path, $base.'/') || str_contains($path, '/../') || str_contains($path, '/./')) {
            throw new \RuntimeException('Cleanup path outside registry: '.$path);
        }
        $relative = substr($path, strlen($base) + 1);
        if ($relative === '' || str_contains($relative, '/') || !preg_match('/^(?:update-[a-f0-9]{24}|[a-f0-9]{32}|\.database-[A-Za-z0-9._-]+)$/D', $relative)) {
            throw new \RuntimeException('Unrecognized cleanup target: '.$path);
        }
        if (is_link($path) || is_link($base) || is_link($backend.'/.symsvel')) {
            throw new \RuntimeException('Symlink refused in cleanup registry.');
        }
        // The transaction root must be a real directory, not a missing or
        // redirected path. Never recurse into an unverified cleanup root.
        if (!is_dir($base) || str_replace(DIRECTORY_SEPARATOR, '/', realpath($base) ?: '') !== $base) {
            throw new \RuntimeException('Invalid transaction directory: '.$base);
        }
        if (is_dir($path)) {
            WorkspaceDatabaseRecoveryJournal::assertCleanupAllowed($path);
        }
    }

}
