<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Update;

use SymSvel\Tooling\Filesystem\LocalMetadata;
use SymSvel\Tooling\Filesystem\NativeTreeRemoval;

/**
 * Transaction checkpoint for npm dependencies and generated Svelte outputs.
 * Kept separate from source snapshots because node_modules and build are excluded there.
 */
final class RuntimeArtifactSnapshot
{
    /** @var array<string, bool> */
    private array $present = [];

    /** @var array<string, string> */
    private array $fingerprints = [];

    /** @var array<string, true> Runtime directories moved into the checkpoint. */
    private array $moved = [];

    /** @var array<string, true> Active worktrees recreated from stable moved originals. */
    private array $workingCopies = [];

    public function __construct(
        private readonly string $component,
        private readonly string $transaction,
        private readonly array $artifacts = ['node_modules', 'build', 'dist', '.svelte-kit'],
        private readonly bool $moveOnCapture = false,
        private readonly bool $keepWorkingCopy = false,
    ) {
    }

    public function capture(): void
    {
        if ($this->moveOnCapture) {
            // A move is atomic only within one filesystem. Never accept PHP's
            // cross-device rename fallback, which could copy then delete data.
            $origin = @stat($this->component);
            $checkpoint = @stat($this->transaction);
            if ($origin === false || $checkpoint === false || $origin['dev'] !== $checkpoint['dev']) {
                throw new \RuntimeException('Runtime snapshot: cannot move across volumes.');
            }
            // Validate every root before moving the first one.
            foreach ($this->artifacts as $name) {
                if (is_link($this->component.'/'.$name)) {
                    throw new \RuntimeException('Runtime snapshot refused: symlink: '.$this->component.'/'.$name);
                }
            }
        }

        try {
            foreach ($this->artifacts as $name) {
                $source = $this->component.'/'.$name;
                if (is_link($source)) {
                    throw new \RuntimeException('Runtime snapshot refused: symlink: '.$source);
                }
                $exists = is_dir($source);
                $this->present[$name] = $exists;
                if (!$exists) {
                    continue;
                }
                $destination = $this->transaction.'/runtime/'.$name;
                if ($this->moveOnCapture) {
                    $checkpointRoot = dirname($destination);
                    if (is_link($checkpointRoot)
                        || (!is_dir($checkpointRoot) && !@mkdir($checkpointRoot, 0700, true) && !is_dir($checkpointRoot))) {
                        throw new \RuntimeException('Untrusted runtime snapshot directory: '.$checkpointRoot);
                    }
                    if (file_exists($destination) || is_link($destination) || !@rename($source, $destination)) {
                        throw new \RuntimeException('Unable to move runtime snapshot: '.$name);
                    }
                    $this->moved[$name] = true;
                    // Hash the *moved original*, not an enormous mutable copy.
                    $this->fingerprints[$name] = $this->fingerprint($destination);
                    if ($this->keepWorkingCopy) {
                        // Composer's build hooks still require the original npm tree.
                        // Copy from the checkpoint, which stays stable during capture.
                        $this->workingCopies[$name] = true;
                        $this->copyTree($destination, $source);
                        if ($this->fingerprint($source) !== $this->fingerprints[$name]) {
                            throw new \RuntimeException('Runtime snapshot: inconsistent working copy: '.$name);
                        }
                    }
                } else {
                    $this->copyTree($source, $destination);
                    $this->fingerprints[$name] = $this->fingerprint($source);
                    if ($this->fingerprint($destination) !== $this->fingerprints[$name]) {
                        throw new \RuntimeException('Inconsistent runtime snapshot: '.$name);
                    }
                }
            }
        } catch (\Throwable $failure) {
            if ($this->moveOnCapture) {
                $errors = [];
                foreach (array_reverse(array_keys($this->moved)) as $name) {
                    $source = $this->component.'/'.$name;
                    $destination = $this->transaction.'/runtime/'.$name;
                    if (isset($this->workingCopies[$name])) {
                        try {
                            $this->removeTree($source);
                            unset($this->workingCopies[$name]);
                        } catch (\Throwable) {
                            $errors[] = $name;
                            continue;
                        }
                    }
                    if (file_exists($source) || is_link($source) || !is_dir($destination) || !@rename($destination, $source)) {
                        $errors[] = $name;
                    } else {
                        unset($this->moved[$name]);
                    }
                }
                if ($errors !== []) {
                    throw new \RuntimeException(
                        'Runtime capture interrupted; directories not restored: '.implode(', ', $errors),
                        0,
                        $failure,
                    );
                }
            }
            throw $failure;
        }
    }

    /** A failed moved capture must keep its checkpoint if recovery was incomplete. */
    public function hasPendingMoves(): bool
    {
        return $this->moved !== [];
    }

    public function restore(): void
    {
        foreach ($this->present as $name => $exists) {
            if ($exists && !is_dir($this->transaction.'/runtime/'.$name)) {
                throw new \RuntimeException('Runtime rollback impossible: missing backup for '.$name);
            }
            if ($exists && $this->fingerprint($this->transaction.'/runtime/'.$name) !== $this->fingerprints[$name]) {
                throw new \RuntimeException('Runtime rollback impossible: altered backup for '.$name);
            }
        }
        foreach ($this->present as $name => $exists) {
            $destination = $this->component.'/'.$name;
            // Composer runs Tooling from vendor. Windows can keep an open
            // launcher mapped until the parent PHP process exits. Reconcile
            // copied checkpoints without deleting identical files.
            if (PHP_OS_FAMILY === 'Windows' && $exists && !$this->moveOnCapture
                && is_dir($destination) && !is_link($destination)) {
                $this->restoreWindowsCopy($this->transaction.'/runtime/'.$name, $destination);
                if ($this->fingerprint($destination) !== $this->fingerprints[$name]) {
                    throw new \RuntimeException('Incomplete runtime rollback: integrity not verified for '.$name);
                }
                continue;
            }
            $this->removeTree($destination);
            if ($exists) {
                if ($this->moveOnCapture) {
                    if (!@rename($this->transaction.'/runtime/'.$name, $destination)) {
                        throw new \RuntimeException('Runtime rollback impossible: move refused for '.$name);
                    }
                    unset($this->moved[$name]);
                } else {
                    $this->copyTree($this->transaction.'/runtime/'.$name, $destination);
                }
                if ($this->fingerprint($destination) !== $this->fingerprints[$name]) {
                    throw new \RuntimeException('Incomplete runtime rollback: integrity not verified for '.$name);
                }
            }
        }
    }

    public function discard(): void
    {
        $this->removeTree($this->transaction.'/runtime');
        if (is_dir($this->transaction) && !rmdir($this->transaction)) {
            throw new \RuntimeException('Unable to clean up runtime snapshot: '.$this->transaction);
        }
    }

    private function fingerprint(string $directory): string
    {
        $entries = ['.' => 'dir:'.(fileperms($directory) & 0777)];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($iterator as $entry) {
            if (LocalMetadata::isIgnored($entry)) {
                continue;
            }
            $path = str_replace(DIRECTORY_SEPARATOR, '/', substr($entry->getPathname(), strlen($directory) + 1));
            if ($entry->isLink()) {
                $entries[$path] = 'link:'.readlink($entry->getPathname());
            } elseif ($entry->isDir()) {
                $entries[$path] = 'dir:'.($entry->getPerms() & 0777);
            } else {
                $hash = hash_file('sha256', $entry->getPathname());
                if ($hash === false) {
                    throw new \RuntimeException('Unable to fingerprint runtime: '.$path);
                }
                $entries[$path] = 'file:'.$hash.':'.($entry->getPerms() & 0777);
            }
        }
        ksort($entries);
        return hash('sha256', json_encode($entries, JSON_THROW_ON_ERROR));
    }

    private function copyTree(string $source, string $destination): void
    {
        if (is_link($destination)) {
            throw new \RuntimeException('Untrusted runtime symlink destination: '.$destination);
        }
        if (!is_dir($destination) && !mkdir($destination, 0700, true) && !is_dir($destination)) {
            throw new \RuntimeException('Unable to create runtime snapshot: '.$destination);
        }
        foreach (new \FilesystemIterator($source) as $entry) {
            if (LocalMetadata::isIgnored($entry)) {
                continue;
            }
            $target = $destination.'/'.$entry->getFilename();
            if ($entry->isLink()) {
                if (!symlink((string) readlink($entry->getPathname()), $target)) {
                    throw new \RuntimeException('Unable to copy runtime symlink: '.$target);
                }
            } elseif ($entry->isDir()) {
                $this->copyTree($entry->getPathname(), $target);
            } elseif (!copy($entry->getPathname(), $target) || !chmod($target, $entry->getPerms() & 0777)) {
                throw new \RuntimeException('Unable to copy runtime file: '.$target);
            }
        }
        if (!chmod($destination, fileperms($source) & 0777)) {
            throw new \RuntimeException('Unable to set runtime directory permissions: '.$destination);
        }
    }

    /** Reconcile a verified copy, preserving identical files and directories. */
    private function restoreWindowsCopy(string $source, string $destination): void
    {
        $parent = realpath(dirname($destination));
        $actual = realpath($destination);
        $expected = $parent === false ? '' : $parent.DIRECTORY_SEPARATOR.basename($destination);
        if ($actual === false || is_link($destination)
            || strcasecmp(str_replace('\\', '/', $actual), str_replace('\\', '/', $expected)) !== 0) {
            throw new \RuntimeException('Runtime rollback: redirected path refused: '.$destination);
        }
        $saved = [];
        foreach (new \FilesystemIterator($source) as $entry) {
            if (!LocalMetadata::isIgnored($entry)) {
                $saved[$entry->getFilename()] = true;
            }
        }
        foreach (new \FilesystemIterator($destination) as $entry) {
            if (!isset($saved[$entry->getFilename()]) && !LocalMetadata::isIgnored($entry)) {
                $this->removeWindowsEntry($entry->getPathname());
            }
        }
        foreach (array_keys($saved) as $name) {
            $from = $source.'/'.$name;
            $to = $destination.'/'.$name;
            clearstatcache(true, $to);
            if (is_link($from)) {
                if (is_link($to) && readlink($from) === readlink($to)) {
                    continue;
                }
                $this->removeWindowsEntry($to);
                if (!symlink((string) readlink($from), $to)) {
                    throw new \RuntimeException('Unable to restore runtime symlink: '.$to);
                }
            } elseif (is_dir($from)) {
                if (!is_dir($to) || is_link($to)) {
                    $this->removeWindowsEntry($to);
                    $this->copyTree($from, $to);
                } else {
                    $this->restoreWindowsCopy($from, $to);
                }
            } else {
                if (is_file($to) && !is_link($to)
                    && hash_file('sha256', $from) === hash_file('sha256', $to)
                    && (fileperms($from) & 0777) === (fileperms($to) & 0777)) {
                    continue;
                }
                $this->removeWindowsEntry($to);
                if (!copy($from, $to) || !chmod($to, fileperms($from) & 0777)) {
                    throw new \RuntimeException('Unable to restore runtime file: '.$to);
                }
            }
        }
        if ((fileperms($source) & 0777) !== (fileperms($destination) & 0777)
            && !chmod($destination, fileperms($source) & 0777)) {
            throw new \RuntimeException('Unable to restore runtime permissions: '.$destination);
        }
    }

    private function removeWindowsEntry(string $path): void
    {
        if (is_link($path)) {
            if (!@unlink($path) && !@rmdir($path)) {
                throw new \RuntimeException('Unable to remove runtime symlink: '.$path);
            }
        } elseif (file_exists($path)) {
            NativeTreeRemoval::remove($path);
        }
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            if (!unlink($path)) {
                throw new \RuntimeException('Unable to remove runtime: '.$path);
            }
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (new \FilesystemIterator($path) as $entry) {
            $this->removeTree($entry->getPathname());
        }
        if (!rmdir($path)) {
            throw new \RuntimeException('Unable to remove runtime: '.$path);
        }
    }
}
