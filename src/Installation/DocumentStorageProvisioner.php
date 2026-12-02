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

    private function assertDirectoryOrMissing(string $path): void
    {
        clearstatcache(true, $path);
        if (is_link($path) || (file_exists($path) && !is_dir($path))) {
            throw new \RuntimeException('documents.provision.unsafe_path');
        }
    }
}
