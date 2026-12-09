<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Composer;

use SymSvel\Tooling\Update\ProjectChannel;
use SymSvel\Tooling\Update\WorkspaceDiagnostic;

/** Adopt missing native runtime requirements during a native Back transaction. */
final readonly class NativeModuleUpdate
{
    /** @param list<string> $packages */
    private function __construct(private string $backend, private string $channel, private array $packages) {}

    public static function prepare(string $backend): self
    {
        $path = $backend.'/config/symsvel-native-modules.json';
        if (!file_exists($path) && !is_link($path)) {
            // Historical Back versions and isolated fixtures without a manifest.
            return new self($backend, ProjectChannel::STABLE, []);
        }
        if (is_link(dirname($path)) || is_link($path) || !is_file($path)) {
            throw WorkspaceDiagnostic::error('native_manifest_untrusted');
        }
        $config = self::read($path, 'native_manifest_invalid');
        if (($config['schema'] ?? null) !== 1 || !is_array($config['modules'] ?? null)
            || !array_is_list($config['modules'])) {
            throw WorkspaceDiagnostic::error('native_manifest_invalid');
        }
        $required = self::packages($config['modules']);
        $components = $config['components'] ?? [];
        if (!is_array($components)) {
            throw WorkspaceDiagnostic::error('native_components_invalid');
        }
        foreach ($components as $scope => $packages) {
            if (!in_array($scope, ['bo', 'app', 'front'], true)
                || !is_array($packages) || !array_is_list($packages)) {
                throw WorkspaceDiagnostic::error('native_components_invalid');
            }
            $packages = self::packages($packages);
            if (is_dir(dirname($backend).'/'.$scope)) {
                array_push($required, ...$packages);
            }
        }
        $root = self::read($backend.'/composer.json', 'composer_manifest_invalid');
        $runtime = $root['require'] ?? [];
        $development = $root['require-dev'] ?? [];
        if (!is_array($runtime) || !is_array($development)) {
            throw WorkspaceDiagnostic::error('composer_manifest_invalid');
        }
        $missing = [];
        foreach (array_unique($required) as $package) {
            if (array_key_exists($package, $runtime)) {
                if (!is_string($runtime[$package]) || trim($runtime[$package]) === '') {
                    throw WorkspaceDiagnostic::error('composer_manifest_invalid');
                }
                continue; // An existing explicit project constraint is not ours to overwrite.
            }
            if (array_key_exists($package, $development)) {
                throw WorkspaceDiagnostic::error('native_adoption_dev_conflict', ['%package%'=>$package]);
            }
            $missing[] = $package;
        }
        return new self($backend, ProjectChannel::read($backend), $missing);
    }

    /** @return list<string> Composer require arguments, without command or options. */
    public function arguments(): array
    {
        return array_map(fn (string $package): string =>
            $this->channel === ProjectChannel::DEV ? $package.':dev-dev' : $package, $this->packages);
    }

    /** Verify adopted packages before any application script, while rollback is active. */
    public function assertInstalled(): void
    {
        if ($this->packages === []) {
            return;
        }
        $root = self::read($this->backend.'/composer.json', 'composer_manifest_invalid');
        $lock = self::read($this->backend.'/composer.lock', 'composer_manifest_invalid');
        $installed = self::read($this->backend.'/vendor/composer/installed.json', 'composer_manifest_invalid');
        $locked = array_column($lock['packages'] ?? [], null, 'name');
        $actual = array_column($installed['packages'] ?? $installed, null, 'name');
        foreach ($this->packages as $package) {
            $constraint = $root['require'][$package] ?? null;
            $version = $locked[$package]['version'] ?? null;
            $valid = is_string($constraint) && $constraint !== '' && is_string($version)
                && ($this->channel === ProjectChannel::DEV
                    ? $constraint === 'dev-dev' && $version === 'dev-dev'
                    : preg_match('/^v?\d+\.\d+\.\d+(?:\.\d+)?$/D', $version));
            if (!$valid || ($actual[$package]['version'] ?? null) !== $version
                || ($actual[$package]['source']['reference'] ?? null) !== ($locked[$package]['source']['reference'] ?? null)
                || ($actual[$package]['dist']['reference'] ?? null) !== ($locked[$package]['dist']['reference'] ?? null)) {
                throw WorkspaceDiagnostic::error('native_adoption_unresolved', ['%package%'=>$package]);
            }
        }
    }

    private static function packages(array $packages): array
    {
        foreach ($packages as $package) {
            if (!is_string($package) || !preg_match('~^symsvel-framework/module-[a-z][a-z0-9]*(?:-[a-z0-9]+)*$~D', $package)) {
                throw WorkspaceDiagnostic::error('native_package_invalid');
            }
        }
        return $packages;
    }

    private static function read(string $path, string $reason): array
    {
        if (!is_file($path) || is_link($path) || !is_readable($path)) {
            throw WorkspaceDiagnostic::error($reason);
        }
        try {
            $value = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw WorkspaceDiagnostic::error($reason, previous: $error);
        }
        if (!is_array($value)) {
            throw WorkspaceDiagnostic::error($reason);
        }
        return $value;
    }
}
