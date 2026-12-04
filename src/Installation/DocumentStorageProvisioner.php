<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Installation;

/**
 * Prepare only the native storage sibling of a canonical backend directory.
 * No permissions repair, arbitrary path creation, or deployment responsibility.
 *
 * @internal
 */
final class DocumentStorageProvisioner
{
    /**
     * Prepare the native layout and return only the two owned Setup variables.
     * The caller remains responsible for atomically publishing the environment.
     *
     * @return array{STORAGE_ROOT: string, STORAGE_PUBLIC_URL: string}
     */
    public function prepareEnvironment(string $backend, string $publicUrl, bool $production): array
    {
        $publicUrl = $this->normalizePublicUrl($publicUrl, $production);
        $result = $this->provision($backend);
        $this->qualifyVolume($result['root']);
        return [
            'STORAGE_ROOT' => str_replace(DIRECTORY_SEPARATOR, '/', $result['root']),
            'STORAGE_PUBLIC_URL' => $publicUrl,
        ];
    }

    /**
     * The CLI has already probed this volume under the selected HTTP account.
     * The local wizard only verifies metadata and publishes configuration.
     * Never attempt a write as the developer account here.
     *
     * @return array{STORAGE_ROOT: string, STORAGE_PUBLIC_URL: string}
     */
    public function prepareQualifiedLocalEnvironment(string $backend, string $publicUrl, int $uid): array
    {
        $publicUrl = $this->normalizePublicUrl($publicUrl, false);
        $this->assertExpectedPosixWriter($backend, $uid);
        return [
            'STORAGE_ROOT' => str_replace(DIRECTORY_SEPARATOR, '/', dirname(realpath($backend)).DIRECTORY_SEPARATOR.'storage'),
            'STORAGE_PUBLIC_URL' => $publicUrl,
        ];
    }

    private function normalizePublicUrl(string $publicUrl, bool $production): string
    {
        $publicUrl = trim($publicUrl);
        if ('' !== $publicUrl) {
            $parts = parse_url($publicUrl);
            $scheme = is_array($parts) ? strtolower($parts['scheme'] ?? '') : '';
            if (false === $parts || false === filter_var($publicUrl, FILTER_VALIDATE_URL)
                || !in_array($scheme, ['http', 'https'], true)
                || ($production && 'https' !== $scheme)
                || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])
                || array_key_exists('query', $parts) || array_key_exists('fragment', $parts)
                || str_contains($publicUrl, '\\')
                || 1 === preg_match('/[\x00-\x20\x7f]/', $publicUrl)
                || (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535))
            ) {
                throw new \InvalidArgumentException('documents.provision.invalid_public_url');
            }
            $publicUrl = rtrim($publicUrl, '/');
        }

        return $publicUrl;
    }

    /**
     * Return only the four native directories, children first. A transfer is
     * allowed only from the current non-root owner of an entirely empty volume.
     * No ownership changes, privilege escalation or recursive walk here.
     *
     * @return list<string>
     */
    public function emptyLocalHandoffPaths(string $backend): array
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() <= 0) {
            throw new \RuntimeException('documents.provision.identity_mismatch');
        }
        $canonical = realpath($backend);
        if ($canonical === false || is_link($backend) || !is_dir($canonical) || basename($canonical) !== 'backend') {
            throw new \RuntimeException('documents.provision.invalid_backend');
        }
        $root = dirname($canonical).DIRECTORY_SEPARATOR.'storage';
        clearstatcache(true, $root);
        if (!file_exists($root) && !is_link($root)) {
            $this->provision($backend);
        }
        $this->assertDirectoryIdentity($root, posix_geteuid(), true);
        $children = array_map(static fn (string $space): string => $root.DIRECTORY_SEPARATOR.$space, ['public', 'private', 'system']);
        if (@scandir($root) !== ['.', '..', 'private', 'public', 'system']) {
            throw new \RuntimeException('documents.provision.nonempty_handoff');
        }
        foreach ($children as $directory) {
            if (@scandir($directory) !== ['.', '..']) {
                throw new \RuntimeException('documents.provision.nonempty_handoff');
            }
        }
        return [...$children, $root];
    }

    /** @return array{root: string, created: list<string>} */
    public function provision(string $backend): array
    {
        if (is_link($backend) || !is_dir($backend)) {
            throw new \RuntimeException('documents.provision.invalid_backend');
        }
        $canonical = realpath($backend);
        if (false === $canonical || 'backend' !== basename($canonical)) {
            throw new \RuntimeException('documents.provision.invalid_backend');
        }

        $root = dirname($canonical).DIRECTORY_SEPARATOR.'storage';
        $directories = [
            $root => 0711,
            $root.DIRECTORY_SEPARATOR.'public' => 0755,
            $root.DIRECTORY_SEPARATOR.'private' => 0700,
            $root.DIRECTORY_SEPARATOR.'system' => 0700,
        ];

        // Reject all existing unsafe nodes before creating any directory.
        foreach ($directories as $path => $mode) {
            $this->assertDirectoryOrMissing($path);
        }

        $created = [];
        foreach ($directories as $path => $mode) {
            $this->assertDirectoryOrMissing($path);
            if (is_dir($path)) {
                continue;
            }

            // Do not widen permissions: respect umask and inherited ACLs.
            // Never chmod/chown an existing directory or traverse its contents.
            if (!@mkdir($path, $mode)) {
                throw new \RuntimeException('documents.provision.create_failed');
            }
            $created[] = $path;
            $this->assertDirectoryOrMissing($path);
        }

        return ['root' => $root, 'created' => $created];
    }

    /**
     * Recovery must never create missing storage directories. Qualify only the
     * existing native volume, after the operator has confirmed its identity.
     */
    public function qualifyExisting(string $backend, string $configuredRoot): string
    {
        $root = $this->existingRoot($backend, $configuredRoot, true);
        $this->qualifyVolume($root);

        return $root;
    }

    /** Resolve the existing volume without provisioning or writing a probe. */
    public function existingRoot(string $backend, string $configuredRoot, bool $requireWritable = false): string
    {
        $canonical = realpath($backend);
        if (false === $canonical || is_link($backend) || !is_dir($canonical) || 'backend' !== basename($canonical)) {
            throw new \RuntimeException('documents.provision.invalid_backend');
        }
        $root = dirname($canonical).DIRECTORY_SEPARATOR.'storage';
        clearstatcache(true, $root);
        if ('' === $configuredRoot || is_link($configuredRoot) || realpath($configuredRoot) !== $root) {
            throw new \RuntimeException('documents.recovery.volume_unavailable');
        }
        foreach ([$root, $root.DIRECTORY_SEPARATOR.'public', $root.DIRECTORY_SEPARATOR.'private', $root.DIRECTORY_SEPARATOR.'system'] as $directory) {
            clearstatcache(true, $directory);
            if (is_link($directory) || !is_dir($directory) || !is_readable($directory) || ($requireWritable && !is_writable($directory))) {
                throw new \RuntimeException('documents.recovery.volume_unavailable');
            }
        }
        return $root;
    }

    /**
     * Exercise the same physical primitives required by the runtime operator.
     * Probe names are random, hidden, contain no document data and are never
     * used to overwrite or clean up pre-existing nodes.
     */
    private function qualifyVolume(string $root): void
    {
        $name = '.documents-probe-'.bin2hex(random_bytes(16));
        $staging = $root.DIRECTORY_SEPARATOR.$name;
        $stream = @fopen($staging, 'xb');
        if (false === $stream) {
            throw new \RuntimeException('documents.provision.probe_failed');
        }

        $directories = [];
        $links = [];
        $cleanupFailed = false;
        try {
            $bytes = random_bytes(32);
            if (!@chmod($staging, 0600)) {
                throw new \RuntimeException('documents.provision.probe_failed');
            }
            $this->assertWriterIdentity($root, $stream);
            if (strlen($bytes) !== @fwrite($stream, $bytes)
                || !@fflush($stream) || !@fsync($stream)) {
                throw new \RuntimeException('documents.provision.probe_failed');
            }
            fclose($stream);

            foreach (['public', 'private', 'system'] as $space) {
                $parent = $root.DIRECTORY_SEPARATOR.$space;
                $this->assertDirectoryOrMissing($parent);
                $directory = $parent.DIRECTORY_SEPARATOR.$name;
                if (!@mkdir($directory, 0700)) {
                    throw new \RuntimeException('documents.provision.probe_failed');
                }
                $directories[] = $directory;
                $target = $directory.DIRECTORY_SEPARATOR.'probe';
                if (!@chmod($staging, 'public' === $space ? 0644 : 0600)
                    || !@link($staging, $target)) {
                    throw new \RuntimeException('documents.provision.probe_failed');
                }
                $links[] = $target;
                if (@file_get_contents($target) !== $bytes) {
                    throw new \RuntimeException('documents.provision.probe_failed');
                }
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            foreach (array_reverse($links) as $link) {
                if (!@unlink($link)) {
                    $cleanupFailed = true;
                }
            }
            foreach (array_reverse($directories) as $directory) {
                if (!@rmdir($directory)) {
                    $cleanupFailed = true;
                }
            }
            if (!@unlink($staging)) {
                $cleanupFailed = true;
            }
            if ($cleanupFailed) {
                throw new \RuntimeException('documents.provision.probe_cleanup_failed');
            }
        }
    }

    /**
     * POSIX: verify ownership with the actual newly created inode, rather
     * than getmyuid() (which identifies the PHP script owner). No ACL grant
     * or recursive permission repair is performed. NTFS owner/ACL semantics
     * are different and require separate deployment qualification.
     *
     * @param resource $probe
     */
    private function assertWriterIdentity(string $root, mixed $probe): void
    {
        if ('Windows' === PHP_OS_FAMILY) {
            return;
        }

        $identity = fstat($probe);
        if (false === $identity || !isset($identity['uid'])) {
            throw new \RuntimeException('documents.provision.identity_mismatch');
        }
        // On systems providing POSIX, also reject unusual filesystem UID
        // mappings inconsistent with the effective PHP process identity.
        if (function_exists('posix_geteuid') && $identity['uid'] !== posix_geteuid()) {
            throw new \RuntimeException('documents.provision.identity_mismatch');
        }

        $this->assertDirectoryIdentity($root, $identity['uid']);
    }

    /**
     * Local wizard preflight for an independently selected HTTP writer.
     * Inspect only the four native directories; never access their contents,
     * change ownership or pretend to have executed the physical writer probe.
     */
    public function assertExpectedPosixWriter(string $backend, int $uid): void
    {
        $canonical = realpath($backend);
        if ('Windows' === PHP_OS_FAMILY || $uid <= 0 || $canonical === false
            || is_link($backend) || !is_dir($canonical) || basename($canonical) !== 'backend') {
            throw new \RuntimeException('documents.provision.identity_mismatch');
        }
        $this->assertDirectoryIdentity(dirname($canonical).DIRECTORY_SEPARATOR.'storage', $uid, true);
    }

    private function assertDirectoryIdentity(string $root, int $uid, bool $requireOwnerAccess = false): void
    {
        $allowed = [
            $root => 0711,
            $root.DIRECTORY_SEPARATOR.'public' => 0755,
            $root.DIRECTORY_SEPARATOR.'private' => 0700,
            $root.DIRECTORY_SEPARATOR.'system' => 0700,
        ];
        foreach ($allowed as $path => $maximumMode) {
            clearstatcache(true, $path);
            $node = @lstat($path);
            if (false === $node || 0040000 !== ($node['mode'] & 0170000)) {
                throw new \RuntimeException('documents.provision.unsafe_path');
            }
            if ($node['uid'] !== $uid) {
                throw new \RuntimeException('documents.provision.identity_mismatch');
            }
            // In particular, Linux named ACL write grants raise the group
            // mask. Do not silently accept them for this single-owner model.
            if (0 !== (($node['mode'] & 0777) & ~$maximumMode)
                || ($requireOwnerAccess && 0700 !== ($node['mode'] & 0700))) {
                throw new \RuntimeException('documents.provision.unsafe_permissions');
            }
        }
    }

    private function assertDirectoryOrMissing(string $path): void
    {
        clearstatcache(true, $path);
        if (is_link($path) || (file_exists($path) && !is_dir($path))) {
            throw new \RuntimeException('documents.provision.unsafe_path');
        }
    }
}
