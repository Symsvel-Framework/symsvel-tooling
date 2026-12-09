<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Composer;

use SymSvel\Tooling\Filesystem\LocalMetadata;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Restore source files across the workspace after a failed Composer operation.
 * Runtime dependencies, generated caches, logs and database state are deliberately outside this scope.
 */
final class WorkspaceFileSnapshot
{
    /** @var array<string, string> */
    private array $files = [];

    /** @var list<string> */
    private array $roots = [];

    /** @var array<string, true> Directories present before the transaction, including empty ones. */
    private array $directories = [];

    /** @var array<string, string> */
    private array $fingerprints = [];

    /**
     * @param list<'backend'|'bo'|'app'|'front'> $components
     *   An empty list preserves the historical full-workspace snapshot.
     */
    public function __construct(
        private readonly string $backend,
        private readonly string $snapshot,
        private readonly array $components = [],
        private readonly array $databaseFiles = [],
    ) {
        foreach ($components as $component) {
            if (!in_array($component, ['backend', 'bo', 'app', 'front'], true)) {
                throw new \InvalidArgumentException('Unknown snapshot component: '.$component);
            }
        }
    }

    public function capture(): void
    {
        $workspace = dirname($this->backend);
        foreach ($this->components === [] ? ['backend', 'bo', 'app', 'front'] : array_unique($this->components) as $component) {
            $root = $component === 'backend' ? $this->backend : $workspace.'/'.$component;
            if (is_link($root)) {
                throw new \RuntimeException('Snapshot refused: untrusted symlinked component: '.$root);
            }
            if (!is_dir($root)) {
                continue;
            }
            $this->roots[] = $root;
            foreach ($this->scanDirectories($root) as $relative => $directory) {
                $this->directories[$component.'/'.$relative] = true;
            }
            foreach ($this->scan($root) as $relative => $path) {
                $key = $component.'/'.$relative;
                $target = $this->snapshot.'/workspace/'.$key;
                $parent = dirname($target);
                while ($parent !== $this->snapshot && $parent !== dirname($parent)) {
                    if (is_link($parent)) {
                        throw new \RuntimeException('Snapshot refused: untrusted symlinked directory: '.$parent);
                    }
                    $parent = dirname($parent);
                }
                if (!is_dir(dirname($target))) {
                    // A regular file in the parent chain is an expected failure
                    // scenario in crash tests: never let mkdir emit a PHP warning.
                    $parent = dirname($target);
                    while (!file_exists($parent) && !is_link($parent) && $parent !== dirname($parent)) {
                        $parent = dirname($parent);
                    }
                    if (!is_dir($parent) || !@mkdir(dirname($target), 0700, true) && !is_dir(dirname($target))) {
                        throw new \RuntimeException('Unable to prepare snapshot: '.$key);
                    }
                }
                if (is_link($path)) {
                    if (!symlink((string) readlink($path), $target)) {
                        throw new \RuntimeException('Unable to back up symlink: '.$key);
                    }
                } else {
                    if (!copy($path, $target)) {
                        throw new \RuntimeException('Unable to back up: '.$key);
                    }
                    if (!chmod($target, fileperms($path) & 0777)) {
                        throw new \RuntimeException('Unable to back up permissions: '.$key);
                    }
                }
                $fingerprint = $this->fingerprint($path);
                if ($this->fingerprint($target) !== $fingerprint) {
                    throw new \RuntimeException('Inconsistent source snapshot: '.$key);
                }
                $this->fingerprints[$key] = $fingerprint;
                $this->files[$key] = $target;
            }
        }
    }

    public function restore(): void
    {
        // Reject redirected checkpoint directories before reading any saved file.
        $snapshotRoot = $this->snapshot.'/workspace';
        if (is_link($snapshotRoot) || ($this->files !== [] && !is_dir($snapshotRoot))) {
            throw new \RuntimeException('Source rollback impossible: missing or symlinked backup directory.');
        }
        foreach ($this->files as $source) {
            $parent = dirname($source);
            while ($parent !== $this->snapshot && $parent !== dirname($parent)) {
                if (is_link($parent)) {
                    throw new \RuntimeException('Source rollback impossible: symlinked backup directory: '.$parent);
                }
                $parent = dirname($parent);
            }
        }
        // Validate every saved source before removing any current workspace file.
        foreach ($this->files as $key => $source) {
            if ((!is_file($source) && !is_link($source)) || $this->fingerprint($source) !== $this->fingerprints[$key]) {
                throw new \RuntimeException('Source rollback impossible: altered backup for '.$key);
            }
        }
        $workspace = dirname($this->backend);
        foreach ($this->roots as $root) {
            if (is_link($root) || !is_dir($root)) {
                throw new \RuntimeException('Rollback blocked: missing or symlinked component: '.$root);
            }
            $component = $root === $this->backend ? 'backend' : basename($root);
            foreach ($this->scan($root) as $relative => $path) {
                if (!isset($this->files[$component.'/'.$relative]) && !unlink($path)) {
                    throw new \RuntimeException('Unable to remove: '.$path);
                }
            }
        }
        foreach ($this->files as $key => $source) {
            [$component, $relative] = explode('/', $key, 2);
            $root = $component === 'backend' ? $this->backend : $workspace.'/'.$component;
            $target = $root.'/'.$relative;
            // Never follow a directory symlink created by the failed operation.
            // Doing so could overwrite files outside the application workspace.
            $parent = dirname($target);
            while ($parent !== $root && $parent !== dirname($parent)) {
                if (is_link($parent)) {
                    throw new \RuntimeException('Rollback blocked: untrusted symlinked directory: '.$parent);
                }
                $parent = dirname($parent);
            }
            if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0775, true) && !is_dir(dirname($target))) {
                throw new \RuntimeException('Unable to restore directory: '.$key);
            }
            // Avoid replacing an already restored or unchanged file, notably
            // the currently executing PHP launcher on Windows.
            clearstatcache(true, $target);
            if ((is_link($target) || is_file($target)) && $this->fingerprint($target) === $this->fingerprints[$key]) {
                continue;
            }
            if (is_link($target) || is_file($target)) {
                if (!unlink($target)) {
                    throw new \RuntimeException('Unable to replace: '.$key);
                }
            }
            if (is_link($source)) {
                if (!symlink((string) readlink($source), $target)) {
                    throw new \RuntimeException('Unable to restore symlink: '.$key);
                }
            } else {
                if (!copy($source, $target)) {
                    throw new \RuntimeException('Unable to restore file: '.$key);
                }
                if (!chmod($target, fileperms($source) & 0777)) {
                    throw new \RuntimeException('Unable to restore permissions: '.$key);
                }
            }
        }
        // Remove only directories created by the failed operation, deepest first.
        // Preserve pre-existing empty directories and never traverse excluded runtime trees.
        foreach ($this->roots as $root) {
            $component = $root === $this->backend ? 'backend' : basename($root);
            $directories = $this->scanDirectories($root);
            uksort($directories, static fn (string $a, string $b): int => substr_count($b, '/') <=> substr_count($a, '/'));
            foreach ($directories as $relative => $directory) {
                if (isset($this->directories[$component.'/'.$relative])
                    || ($component === 'backend' && $relative === 'var'
                        && (file_exists($root.'/var/cache') || is_link($root.'/var/cache')
                            || file_exists($root.'/var/log') || is_link($root.'/var/log')))) {
                    continue;
                }
                // A desktop metadata file must not prevent removal of a directory
                // created by the failed operation. Never follow a symbolic link.
                $metadata = new \SplFileInfo($directory.'/.DS_Store');
                if (LocalMetadata::isIgnored($metadata) && !@unlink($metadata->getPathname())) {
                    throw new \RuntimeException('Source rollback: unable to remove local metadata: '.$metadata->getPathname());
                }
                if (!@rmdir($directory)) {
                    throw new \RuntimeException('Source rollback: created directory not empty or unable to remove: '.$directory);
                }
            }
        }
        $this->verifyRestoration();
        if (in_array($this->backend, $this->roots, true)) {
            // Compiled PHP from the failed dependency set must not survive rollback.
            // Keep the cache root and its inherited ACLs; never rewind logs.
            $cache = $this->backend.'/var/cache';
            if (is_link($this->backend.'/var') || is_link($cache) || (file_exists($cache) && !is_dir($cache))) {
                throw new \RuntimeException('Rollback blocked: untrusted symlinked directory: '.$cache);
            }
            if (is_dir($cache)) {
                $filesystem = new Filesystem();
                foreach (new \FilesystemIterator($cache, \FilesystemIterator::SKIP_DOTS) as $entry) {
                    $filesystem->remove($entry->getPathname());
                }
            }
        }
    }

    /** Verify every restored source and reject files left behind by rollback. */
    private function verifyRestoration(): void
    {
        foreach ($this->roots as $root) {
            $component = $root === $this->backend ? 'backend' : basename($root);
            foreach ($this->scan($root) as $relative => $path) {
                $key = $component.'/'.$relative;
                if (!isset($this->fingerprints[$key]) || $this->fingerprint($path) !== $this->fingerprints[$key]) {
                    throw new \RuntimeException('Source rollback not verified: '.$key);
                }
            }
        }
        foreach ($this->files as $key => $source) {
            [$component, $relative] = explode('/', $key, 2);
            $root = $component === 'backend' ? $this->backend : dirname($this->backend).'/'.$component;
            $target = $root.'/'.$relative;
            if ((!is_file($target) && !is_link($target)) || $this->fingerprint($target) !== $this->fingerprints[$key]) {
                throw new \RuntimeException('Source rollback not verified: '.$key);
            }
        }
    }

    public function discard(): void
    {
        $root = $this->snapshot.'/workspace';
        if (!is_dir($root)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                if (!rmdir($entry->getPathname())) {
                    throw new \RuntimeException('Unable to clean up snapshot: '.$entry->getPathname());
                }
            } elseif (!unlink($entry->getPathname())) {
                throw new \RuntimeException('Unable to clean up snapshot: '.$entry->getPathname());
            }
        }
        if (!rmdir($root)) {
            throw new \RuntimeException('Unable to clean up snapshot: '.$root);
        }
    }

    private function fingerprint(string $path): string
    {
        if (is_link($path)) {
            return 'link:'.readlink($path);
        }
        $hash = hash_file('sha256', $path);
        if ($hash === false) {
            throw new \RuntimeException('Unable to fingerprint source: '.$path);
        }
        return 'file:'.$hash.':'.(fileperms($path) & 0777);
    }

    /** Match only the two runtime roots, not other var data or interface paths. */
    public static function isBackendRuntimePath(string $relative): bool
    {
        return in_array($relative, ['var/cache', 'var/log'], true)
            || str_starts_with($relative, 'var/cache/') || str_starts_with($relative, 'var/log/');
    }

    /** @return array<string, string> */
    private function scanDirectories(string $root): array
    {
        $directory = new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS);
        $filtered = new \RecursiveCallbackFilterIterator($directory, function (\SplFileInfo $entry) use ($root): bool {
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($entry->getPathname(), strlen($root) + 1));
            if (in_array(str_replace(DIRECTORY_SEPARATOR, '/', $entry->getPathname()), $this->databaseFiles, true)) {
                return false;
            }
            if ($root === $this->backend && self::isBackendRuntimePath($relative)) {
                return false;
            }
            if ($entry->isDir() && !$entry->isLink()) {
                return !in_array($entry->getFilename(), ['node_modules', '.git', '.svelte-kit', '.next', 'build', 'dist', '.cache'], true)
                    && !($entry->getFilename() === 'vendor' && str_replace(DIRECTORY_SEPARATOR, '/', $entry->getPath()) === str_replace(DIRECTORY_SEPARATOR, '/', $root))
                    && !($entry->getFilename() === 'transactions' && basename(dirname($entry->getPathname())) === '.symsvel');
            }
            return true;
        });
        $directories = [];
        foreach (new \RecursiveIteratorIterator($filtered, \RecursiveIteratorIterator::SELF_FIRST) as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                $directories[str_replace(DIRECTORY_SEPARATOR, '/', substr($entry->getPathname(), strlen($root) + 1))] = $entry->getPathname();
            }
        }
        return $directories;
    }

    /** @return array<string, string> */
    private function scan(string $root): array
    {
        $directory = new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS);
        $filtered = new \RecursiveCallbackFilterIterator($directory, function (\SplFileInfo $entry) use ($root): bool {
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($entry->getPathname(), strlen($root) + 1));
            if (in_array(str_replace(DIRECTORY_SEPARATOR, '/', $entry->getPathname()), $this->databaseFiles, true)) {
                return false;
            }
            if ($root === $this->backend && self::isBackendRuntimePath($relative)) {
                return false;
            }
            if ($entry->isDir() && !$entry->isLink()) {
                return !in_array($entry->getFilename(), ['node_modules', '.git', '.svelte-kit', '.next', 'build', 'dist', '.cache'], true)
                    && !($entry->getFilename() === 'vendor' && str_replace(DIRECTORY_SEPARATOR, '/', $entry->getPath()) === str_replace(DIRECTORY_SEPARATOR, '/', $root))
                    && !($entry->getFilename() === 'transactions' && basename(dirname($entry->getPathname())) === '.symsvel');
            }

            return true;
        });
        $files = [];
        foreach (new \RecursiveIteratorIterator($filtered) as $entry) {
            if (LocalMetadata::isIgnored($entry) || (!$entry->isFile() && !$entry->isLink())) {
                continue;
            }
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($entry->getPathname(), strlen($root) + 1));
            if ($root === $this->backend && in_array($relative, ['composer.json', 'composer.lock', 'symfony.lock', '.symsvel/cleanup-pending.json'], true)) {
                continue;
            }
            $files[$relative] = $entry->getPathname();
        }

        return $files;
    }
}
