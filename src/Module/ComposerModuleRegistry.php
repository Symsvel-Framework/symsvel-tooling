<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Module;

/**
 * Discovers installed SymSvel packages through Composer's installed metadata.
 * Unlike the legacy workspace registry, this never scans arbitrary directories.
 */
final class ComposerModuleRegistry
{
    public function __construct(private readonly ModuleManifest $reader = new ModuleManifest())
    {
    }

    /** @return array<string, array{path: string, manifest: array<string, mixed>}> */
    public function discover(string $backend): array
    {
        $backend = realpath($backend) ?: throw new \InvalidArgumentException('Backend not found.');
        $installed = $backend.'/vendor/composer/installed.json';
        if (!is_file($installed) || is_link($installed)) {
            throw new \RuntimeException('Composer metadata not found: '.$installed);
        }
        $data = json_decode((string) file_get_contents($installed), true, 512, JSON_THROW_ON_ERROR);
        $packages = $data['packages'] ?? $data;
        if (!is_array($packages) || !array_is_list($packages)) {
            throw new \InvalidArgumentException('Invalid installed.json format.');
        }

        $modules = [];
        foreach ($packages as $package) {
            if (!is_array($package) || !is_string($package['name'] ?? null)) {
                throw new \InvalidArgumentException('Invalid Composer package.');
            }
            if (!preg_match('~^symsvel-framework/module-([a-z][a-z0-9]*(?:-[a-z0-9]+)*)$~D', $package['name'], $matches)) {
                continue;
            }
            $slug = $matches[1];
            $relative = $package['install-path'] ?? '../symsvel-framework/module-'.$slug;
            if (!is_string($relative) || $relative === '') {
                throw new \InvalidArgumentException('Invalid Composer path: '.$slug);
            }
            // Composer path repositories may be symlinks to local module sources.
            // Validate the vendor entry, not the resolved symlink destination.
            $entry = $backend.'/vendor/symsvel-framework/module-'.$slug;
            $path = realpath($backend.'/vendor/composer/'.$relative);
            if (!file_exists($entry) || $path === false || realpath($entry) !== $path) {
                throw new \InvalidArgumentException('Module outside allowed vendor directory: '.$slug);
            }
            $manifest = $this->reader->read($path);
            $expected = implode('', array_map('ucfirst', explode('-', $slug)));
            if ($manifest['name'] !== $expected) {
                throw new \InvalidArgumentException('Manifest name mismatch: '.$slug);
            }
            if (isset($modules[$slug])) {
                throw new \InvalidArgumentException('Duplicate Composer module: '.$slug);
            }
            $modules[$slug] = ['path' => $path, 'manifest' => $manifest];
        }
        ksort($modules, SORT_STRING);

        return $modules;
    }
}
