<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Installation;

/**
 * Persistent technical maintenance, independent of Settings and of Symfony.
 * Coordinates the marker and native request lock, not the migration engine.
 */
final class TechnicalMaintenanceState
{
    /**
     * Bootstrap the two permanent native locks before the local Setup opens.
     * Existing inodes are read only: never replace, truncate or chmod them.
     */
    public function initializeLocks(string $workspace): void
    {
        $root = realpath($workspace);
        if ($root === false) {
            throw new \RuntimeException('documents.recovery.transition_lock_unsafe');
        }
        $directory = $root.'/.symsvel';
        if (is_link($directory) || !is_dir($directory) || !is_readable($directory)) {
            throw new \RuntimeException('documents.recovery.transition_lock_unsafe');
        }
        $paths = [
            $directory.'/maintenance-state.lock' => 'transition',
            $directory.'/maintenance-requests.lock' => 'request',
        ];
        // Reject unsafe existing nodes before creating any missing lock.
        foreach ($paths as $path => $kind) {
            clearstatcache(true, $path);
            if (is_link($path) || (file_exists($path) && !is_file($path))) {
                throw new \RuntimeException('documents.recovery.'.$kind.'_lock_unsafe');
            }
        }
        foreach ($paths as $path => $kind) {
            $lock = @fopen($path, 'rb');
            if ($lock === false && !file_exists($path) && !is_link($path)) {
                $lock = @fopen($path, 'x+b');
                if ($lock !== false) {
                    // Only the exclusively created inode is initialized.
                    $ok = @chmod($path, 0644);
                    fclose($lock);
                    if (!$ok) {
                        throw new \RuntimeException('documents.recovery.'.$kind.'_lock_unreadable');
                    }
                    $lock = @fopen($path, 'rb');
                } elseif (!is_link($path) && is_file($path)) {
                    $lock = @fopen($path, 'rb');
                }
            }
            if ($lock === false) {
                throw new \RuntimeException('documents.recovery.'.$kind.'_lock_unreadable');
            }
            fclose($lock);
        }
    }

    public function enter(string $workspace, string $revision): void
    {
        $this->validateRevision($revision);
        $this->withLock($workspace, function (string $directory) use ($revision): void {
            $path = $directory.'/maintenance.json';
            $current = $this->read($path);
            if ($current !== null) {
                if ($current !== $revision) {
                    throw new \DomainException('Resume the interrupted maintenance revision first.');
                }

                return;
            }

            $temporary = tempnam($directory, '.maintenance-');
            if ($temporary === false) {
                throw new \RuntimeException('Unable to prepare maintenance state.');
            }
            try {
                $json = json_encode(['schema' => 1, 'revision' => $revision], JSON_THROW_ON_ERROR)."\n";
                if (realpath(dirname($temporary)) !== realpath($directory) || file_put_contents($temporary, $json) !== strlen($json)
                    || !chmod($temporary, 0644) || !rename($temporary, $path)) {
                    throw new \RuntimeException('Unable to publish maintenance state.');
                }
            } finally {
                if (is_file($temporary)) {
                    unlink($temporary);
                }
            }
        });
    }

    /**
     * Run a single delivery under both transition and exclusive request locks.
     * The callback owns mutation and actual verification, including any
     * production migration recovery. Failure retains the marker.
     *
     * @param callable():bool $deliverAndVerify
     */
    public function deliver(string $workspace, string $revision, callable $deliverAndVerify, int $timeoutSeconds = 120): void
    {
        if ($timeoutSeconds < 0 || $timeoutSeconds > 3600) {
            throw new \InvalidArgumentException('Invalid request drain timeout.');
        }
        $this->enter($workspace, $revision);
        $this->withLock($workspace, function (string $directory) use ($revision, $deliverAndVerify, $timeoutSeconds): void {
            $path = $directory.'/maintenance.json';
            if ($this->read($path) !== $revision) {
                throw new \DomainException('Maintenance revision does not match.');
            }
            $this->assertNoRecovery($directory, true);
            $this->withDrainedRequests($directory, $timeoutSeconds, function () use ($directory, $path, $revision, $deliverAndVerify): void {
                // A production migration journal may be resumed only by the
                // existing delivery engine. All journals must be gone before release.
                if ($deliverAndVerify() !== true) {
                    throw new \RuntimeException('Delivery verification failed; maintenance remains active.');
                }
                $this->assertNoRecovery($directory);
                if ($this->read($path) !== $revision || !unlink($path)) {
                    throw new \RuntimeException('Unable to release technical maintenance.');
                }
            });
        });
    }

    /**
     * Internal, synchronous offline operation, independent of Git delivery.
     * The caller must stop/coordinate non-HTTP writers, suspend delivery
     * dispatch and verify that no delivery is running, and verify the volume.
     * Never borrow, create or release a persistent deployment marker.
     *
     * @internal
     * @param callable():void $operation
     */
    public function withQuiescedRequests(string $workspace, bool $writersStopped, callable $operation, int $timeoutSeconds = 120): void
    {
        if (PHP_SAPI !== 'cli' || !$writersStopped) {
            throw new \DomainException('documents.recovery.writers_not_confirmed');
        }
        if ($timeoutSeconds < 0 || $timeoutSeconds > 3600) {
            throw new \InvalidArgumentException('documents.recovery.invalid_timeout');
        }

        // Hold the native transition lock across the operation. Delivery
        // mutation cannot enter this scope, but transport preflight happens
        // before this lock; dispatch must be suspended by the operator.
        $this->withLock($workspace, function (string $directory) use ($operation, $timeoutSeconds): void {
            $marker = $directory.'/maintenance.json';
            clearstatcache(true, $marker);
            if (is_link($marker) || file_exists($marker)) {
                throw new \DomainException('documents.recovery.delivery_active');
            }
            $git = dirname($directory).'/backend/.git';
            clearstatcache(true, $git);
            // Do not infer absence of a pending release from an inaccessible
            // Git directory. Only traversal is needed on POSIX.
            if (is_link($git) || (file_exists($git) && (!is_dir($git)
                || ('Windows' !== PHP_OS_FAMILY && !is_executable($git))))) {
                throw new \RuntimeException('documents.recovery.delivery_state_unavailable');
            }
            $pending = $git.'/symsvel-deploy.pending';
            clearstatcache(true, $pending);
            if (is_link($pending) || file_exists($pending)) {
                throw new \DomainException('documents.recovery.delivery_active');
            }
            $this->assertNoRecovery($directory);
            // The installed Back denies shared-lock acquisition while this
            // exclusive lock is held, even without a deployment marker.
            $this->withDrainedRequests($directory, $timeoutSeconds, $operation, false);
        }, true);
    }

    /** @param callable():void $operation */
    private function withDrainedRequests(string $directory, int $timeoutSeconds, callable $operation, bool $persistentMarker = true): void
    {
        $path = $directory.'/maintenance-requests.lock';
        clearstatcache(true, $path);
        // Do not create a missing lock here: the installed Back must already
        // participate in this protocol. A marker alone cannot prove that.
        if (is_link($path) || !is_file($path)) {
            throw new \RuntimeException($persistentMarker ? 'Native request lock is missing or unsafe; maintenance remains active.' : 'documents.recovery.request_lock_unsafe');
        }
        $lock = @fopen($path, 'rb');
        if ($lock === false) {
            throw new \RuntimeException($persistentMarker ? 'Native request lock is unreadable; maintenance remains active.' : 'documents.recovery.request_lock_unreadable');
        }
        try {
            $deadline = hrtime(true) + $timeoutSeconds * 1_000_000_000;
            do {
                if (flock($lock, LOCK_EX | LOCK_NB)) {
                    $operation();
                    return;
                }
                if (hrtime(true) >= $deadline) {
                    break;
                }
                usleep(50_000);
            } while (true);
            throw new \RuntimeException($persistentMarker ? 'Request drain timed out; maintenance remains active.' : 'documents.recovery.request_drain_timeout');
        } finally {
            fclose($lock);
        }
    }

    /** Read-only check for the local readiness command; never clears the gate. */
    public function assertActiveRevision(string $workspace, string $revision): void
    {
        $this->validateRevision($revision);
        $root = realpath($workspace);
        if ($root === false || (new SetupState())->read($root) !== SetupState::COMPLETED) {
            throw new \DomainException('Technical maintenance requires a completed Setup.');
        }
        $directory = $root.'/.symsvel';
        if (is_link($directory) || !is_dir($directory) || !is_readable($directory)
            || $this->read($directory.'/maintenance.json') !== $revision) {
            throw new \RuntimeException('Expected technical maintenance revision is not active.');
        }
    }

    private function validateRevision(string $revision): void
    {
        if (preg_match('/^[a-f0-9]{40}$/D', $revision) !== 1) {
            throw new \InvalidArgumentException('Invalid maintenance revision.');
        }
    }

    private function read(string $path): ?string
    {
        clearstatcache(true, $path);
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new \RuntimeException('Unsafe maintenance state.');
        }
        if (!file_exists($path)) {
            return null;
        }
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new \RuntimeException('Unreadable maintenance state.');
        }
        $state = json_decode($contents, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($state) || ($state['schema'] ?? null) !== 1
            || !is_string($state['revision'] ?? null) || preg_match('/^[a-f0-9]{40}$/D', $state['revision']) !== 1) {
            throw new \RuntimeException('Invalid maintenance state.');
        }

        return $state['revision'];
    }

    private function assertNoRecovery(string $directory, bool $allowProduction = false): void
    {
        foreach (['production-migrations.json', 'migration-recovery.json', 'module-removal-recovery.json'] as $name) {
            if ($allowProduction && $name === 'production-migrations.json') {
                continue;
            }
            $path = $directory.'/'.$name;
            clearstatcache(true, $path);
            if (is_link($path) || file_exists($path)) {
                throw new \RuntimeException('Unresolved production recovery; maintenance remains active.');
            }
        }
    }

    /** @param callable(string):void $operation */
    private function withLock(string $workspace, callable $operation, bool $offline = false): void
    {
        $root = realpath($workspace);
        if ($root === false || (new SetupState())->read($root) !== SetupState::COMPLETED) {
            throw new \DomainException('Technical maintenance requires a completed Setup.');
        }
        $directory = $root.'/.symsvel';
        $path = $directory.'/maintenance-state.lock';
        if (!is_dir($directory) || is_link($directory) || !is_readable($directory)
            || (!$offline && !is_writable($directory))
            || is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new \RuntimeException($offline ? 'documents.recovery.transition_lock_unsafe' : 'Unsafe or inaccessible maintenance directory.');
        }
        // Existing native locks contain no data. Both identities may acquire
        // the same inode read-only; only delivery needs to publish a marker.
        // On a fresh project create exclusively if already authorized.
        // Never chmod, truncate or unlink an existing lock.
        $lock = @fopen($path, 'rb');
        if ($lock === false && !file_exists($path) && !is_link($path) && is_writable($directory)) {
            $lock = @fopen($path, 'x+b');
            if ($lock === false && is_file($path) && !is_link($path)) {
                $lock = @fopen($path, 'rb');
            }
        }
        if ($lock === false) {
            throw new \RuntimeException($offline ? 'documents.recovery.transition_lock_unreadable' : 'Unable to open maintenance state lock.');
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new \RuntimeException($offline ? 'documents.recovery.transition_busy' : 'Another maintenance state transition is running.');
            }
            $operation($directory);
        } finally {
            fclose($lock);
        }
    }
}
