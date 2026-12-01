<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Installation;

/**
 * Persistent technical maintenance, independent of Settings and of Symfony.
 * This is a state writer, not a request-draining or deployment engine.
 */
final class TechnicalMaintenanceState
{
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
     * Internal operation for the eventual delivery orchestrator. Never expose
     * it as an unrestricted HTTP or CLI switch. A false result or exception
     * leaves the marker in place.
     *
     * @param callable():bool $verifyDelivery
     */
    public function complete(string $workspace, string $revision, callable $verifyDelivery): void
    {
        $this->validateRevision($revision);
        $this->withLock($workspace, function (string $directory) use ($revision, $verifyDelivery): void {
            $path = $directory.'/maintenance.json';
            if ($this->read($path) !== $revision) {
                throw new \DomainException('Maintenance revision does not match.');
            }
            $this->assertNoRecovery($directory);
            if ($verifyDelivery() !== true) {
                throw new \RuntimeException('Delivery verification failed; maintenance remains active.');
            }
            $this->assertNoRecovery($directory);
            if ($this->read($path) !== $revision || !unlink($path)) {
                throw new \RuntimeException('Unable to release technical maintenance.');
            }
        });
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

    private function assertNoRecovery(string $directory): void
    {
        foreach (['production-migrations.json', 'migration-recovery.json', 'module-removal-recovery.json'] as $name) {
            $path = $directory.'/'.$name;
            clearstatcache(true, $path);
            if (is_link($path) || file_exists($path)) {
                throw new \RuntimeException('Unresolved production recovery; maintenance remains active.');
            }
        }
    }

    /** @param callable(string):void $operation */
    private function withLock(string $workspace, callable $operation): void
    {
        $root = realpath($workspace);
        if ($root === false || (new SetupState())->read($root) !== SetupState::COMPLETED) {
            throw new \DomainException('Technical maintenance requires a completed Setup.');
        }
        $directory = $root.'/.symsvel';
        $path = $directory.'/maintenance-state.lock';
        if (!is_dir($directory) || is_link($directory) || !is_readable($directory) || !is_writable($directory)
            || is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new \RuntimeException('Unsafe or inaccessible maintenance directory.');
        }
        // Keep the lock inode stable across transitions; never unlink it.
        $lock = fopen($path, 'c+b');
        if ($lock === false) {
            throw new \RuntimeException('Unable to open maintenance state lock.');
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new \RuntimeException('Another maintenance state transition is running.');
            }
            $operation($directory);
        } finally {
            fclose($lock);
        }
    }
}
