<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Composer;

/**
 * Persistent snapshot of the root Composer manifests.
 *
 * Does not restore vendor/, database changes or Flex recipe side effects.
 * The caller must perform a separate, script-free Composer recovery.
 */
final class ComposerTransactionSnapshot
{
    private const FILES = ['composer.json', 'composer.lock', 'symfony.lock'];

    public function begin(string $backend): string
    {
        $backend = realpath($backend) ?: throw new \RuntimeException('Backend not found.');
        if (!is_file($backend.'/composer.json')) {
            throw new \RuntimeException('composer.json not found.');
        }
        foreach (self::FILES as $name) {
            if (is_link($backend.'/'.$name)) {
                throw new \RuntimeException('Symlink refused for Composer manifest: '.$name);
            }
        }
        if (is_link($backend.'/.symsvel') || is_link($backend.'/.symsvel/transactions')) {
            throw new \RuntimeException('Symlink refused for transaction directory.');
        }
        $base = $backend.'/.symsvel/transactions';
        if (!is_dir($base) && !mkdir($base, 0700, true) && !is_dir($base)) {
            throw new \RuntimeException('Unable to create transaction registry.');
        }
        $id = bin2hex(random_bytes(16));
        $directory = $base.'/'.$id;
        if (!mkdir($directory, 0700)) {
            throw new \RuntimeException('Unable to create transaction.');
        }
        $state = [];
        $fingerprints = [];
        $modes = [];
        foreach (self::FILES as $name) {
            $source = $backend.'/'.$name;
            if (is_link($source)) {
                throw new \RuntimeException('Symlink refused for Composer manifest: '.$name);
            }
            $present = is_file($source);
            $state[$name] = $present;
            if ($present) {
                $fingerprint = hash_file('sha256', $source);
                if ($fingerprint === false || !copy($source, $directory.'/'.$name)
                    || hash_file('sha256', $directory.'/'.$name) !== $fingerprint) {
                    throw new \RuntimeException('Unable to back up Composer file: '.$name);
                }
                $fingerprints[$name] = $fingerprint;
                $modes[$name] = fileperms($source) & 0777;
                if (!chmod($directory.'/'.$name, $modes[$name])) {
                    throw new \RuntimeException('Unable to set Composer snapshot permissions: '.$name);
                }
            }
        }
        $written = file_put_contents($directory.'/manifest.json', json_encode([
            'schema' => 1,
            'backend' => $backend,
            'files' => $state,
            'fingerprints' => $fingerprints,
            'modes' => $modes,
            'status' => 'pending',
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        if ($written === false) {
            throw new \RuntimeException('Unable to write transaction manifest: '.$directory);
        }
        return $directory;
    }

    /** Restore root manifests only. Does not claim Composer rollback. */
    public function restoreManifests(string $backend, string $directory): void
    {
        $backend = realpath($backend) ?: throw new \RuntimeException('Backend not found.');
        $manifest = $this->read($backend, $directory);
        // Preflight all saved manifests before overwriting any current file.
        foreach (self::FILES as $name) {
            if (!$manifest['files'][$name]) {
                continue;
            }
            $source = $directory.'/'.$name;
            if (!is_file($source) || is_link($source)
                || hash_file('sha256', $source) !== ($manifest['fingerprints'][$name] ?? null)
                || (fileperms($source) & 0777) !== ($manifest['modes'][$name] ?? null)) {
                throw new \RuntimeException('Composer backup altered: '.$name);
            }
        }
        foreach (self::FILES as $name) {
            $destination = $backend.'/'.$name;
            if ($manifest['files'][$name]) {
                if (is_link($destination) && !unlink($destination)) {
                    throw new \RuntimeException('Unable to remove Composer symlink: '.$name);
                }
                if (!is_file($directory.'/'.$name)
                    || !copy($directory.'/'.$name, $destination)
                    || !chmod($destination, $manifest['modes'][$name])) {
                    throw new \RuntimeException('Unable to restore Composer file: '.$name);
                }
                if (hash_file('sha256', $destination) !== $manifest['fingerprints'][$name]
                    || (fileperms($destination) & 0777) !== $manifest['modes'][$name]) {
                    throw new \RuntimeException('Composer restoration not verified: '.$name);
                }
            } elseif ((is_file($destination) || is_link($destination)) && !unlink($destination)) {
                throw new \RuntimeException('Unable to remove Composer file: '.$name);
            }
        }
    }

    public function finish(string $backend, string $directory): void
    {
        $manifest = $this->read(realpath($backend) ?: $backend, $directory);
        foreach (self::FILES as $name) {
            if ($manifest['files'][$name]) {
                unlink($directory.'/'.$name);
            }
        }
        unlink($directory.'/manifest.json');
        rmdir($directory);
    }

    /** @return array<string, mixed> */
    private function read(string $backend, string $directory): array
    {
        $root = realpath($backend.'/.symsvel/transactions');
        $actual = realpath($directory);
        if ($root === false || $actual === false || dirname($actual) !== $root) {
            throw new \RuntimeException('Transaction outside registry.');
        }
        if (is_link($actual.'/manifest.json') || !is_file($actual.'/manifest.json')) {
            throw new \RuntimeException('Transaction manifest missing or symlinked.');
        }
        $data = json_decode((string) file_get_contents($actual.'/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data) || ($data['schema'] ?? null) !== 1 || ($data['backend'] ?? null) !== $backend
            || !isset($data['files']) || !is_array($data['files'])
            || !array_key_exists('composer.json', $data['files'])
            || !array_key_exists('composer.lock', $data['files'])
            || !array_key_exists('symfony.lock', $data['files'])
            || !is_bool($data['files']['composer.json']) || !is_bool($data['files']['composer.lock'])
            || !is_bool($data['files']['symfony.lock']) || !isset($data['fingerprints']) || !is_array($data['fingerprints'])
            || !isset($data['modes']) || !is_array($data['modes'])) {
            throw new \RuntimeException('Invalid transaction manifest.');
        }
        foreach (self::FILES as $name) {
            if ($data['files'][$name] && (!isset($data['fingerprints'][$name])
                || !is_string($data['fingerprints'][$name])
                || !preg_match('/^[a-f0-9]{64}$/D', $data['fingerprints'][$name])
                || !isset($data['modes'][$name]) || !is_int($data['modes'][$name])
                || $data['modes'][$name] < 0 || $data['modes'][$name] > 0777)) {
                throw new \RuntimeException('Invalid Composer fingerprint: '.$name);
            }
        }
        return $data;
    }
}
