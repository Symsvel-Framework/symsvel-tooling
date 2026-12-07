<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Composer;

use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;
use SymSvel\Tooling\Installation\SetupState;
use SymSvel\Tooling\Module\ComposerModuleRegistry;
use SymSvel\Tooling\Module\ModuleMigrationRegistry;
use SymSvel\Tooling\Update\ProjectChannel;

/** Separate initial optional installation, after a successfully published native inventory. */
final class OptionalBootstrapGuard
{
    private const PREFIX = 'symsvel-framework/module-';
    private const PACKAGE = '~^symsvel-framework/module-[a-z][a-z0-9]*(?:-[a-z0-9]+)*$~D';
    private array $requested = [];
    private readonly string $channel;

    public function __construct(
        private readonly string $backend,
        private readonly array $native,
        private readonly array $inactiveNative,
    ) {
        $this->channel = ProjectChannel::read($backend);
    }

    /** @param list<string> $arguments */
    public function before(array $arguments): void
    {
        $this->assertPending();
        $this->assertNative(true);
        foreach ($arguments as $argument) {
            if (!is_string($argument)) throw self::error('package');
            $package = explode(':', $argument, 2)[0];
            $expected = $this->channel === ProjectChannel::DEV ? $package.':dev-dev' : $package;
            if ($argument !== $expected || !preg_match(self::PACKAGE, $package)
                || in_array($package, $this->native, true) || in_array($package, $this->inactiveNative, true)
                || isset($this->requested[$package])) {
                throw self::error('package', ['%package%' => $package]);
            }
            $slug = substr($package, strlen(self::PREFIX));
            $local = dirname($this->backend).'/modules/'.$slug;
            if (file_exists($local) || is_link($local)) {
                throw self::error('public_source', ['%package%' => $package]);
            }
            $this->requested[$package] = true;
        }
        if ($this->requested === []) throw self::error('operation');
    }

    /** Run inside the existing Composer checkpoint, before application scripts. */
    public function after(): void
    {
        $this->assertPending();
        $this->assertNative(false);
        $lock = $this->read($this->backend.'/composer.lock');
        $locked = array_column($lock['packages'] ?? [], null, 'name');
        $installed = $this->installed();
        $scopes = array_values(array_filter(['bo', 'app', 'front'], fn (string $scope): bool => is_dir(dirname($this->backend).'/'.$scope)));
        foreach (array_keys($this->requested) as $package) {
            $entry = $locked[$package] ?? [];
            $resolved = $installed[$package] ?? [];
            $slug = substr($package, strlen(self::PREFIX));
            $source = $entry['source']['url'] ?? '';
            $expectedRepo = 'Symsvel-Framework/symsvel-module-'.$slug.'.git';
            $sourceOk = is_string($source) && in_array(strtolower($source), array_map('strtolower', [
                'https://github.com/'.$expectedRepo,
                'git@github.com:'.$expectedRepo,
                'ssh://git@github.com/'.$expectedRepo,
            ]), true);
            $version = $entry['version'] ?? null;
            $channelOk = is_string($version) && ($this->channel === ProjectChannel::DEV
                ? $version === 'dev-dev' : preg_match('/^v?\d+\.\d+\.\d+(?:\.\d+)?$/D', $version));
            if (!$sourceOk || !$channelOk || ($entry['source']['type'] ?? null) !== 'git'
                || ($entry['dist']['type'] ?? null) === 'path'
                || ($resolved['version'] ?? null) !== $version
                || !is_string($entry['source']['reference'] ?? null)
                || ($resolved['source']['reference'] ?? null) !== $entry['source']['reference']) {
                throw self::error('public_source', ['%package%' => $package]);
            }
            $meta = $entry['extra']['symsvel-module']['catalogue'] ?? null;
            $requires = is_array($meta) ? ($meta['requiresAny'] ?? null) : null;
            if (!is_array($meta) || ($meta['schema'] ?? null) !== 1
                || ($resolved['extra']['symsvel-module']['catalogue'] ?? null) !== $meta
                || !is_array($requires) || !array_is_list($requires)
                || array_filter($requires, static fn ($value) => !in_array($value, ['bo', 'app', 'front'], true))
                || ($requires !== [] && array_intersect($requires, $scopes) === [])) {
                throw self::error('metadata', ['%package%' => $package]);
            }
            foreach (['name', 'description'] as $field) {
                foreach (['en', 'fr'] as $locale) {
                    $label = $meta[$field][$locale] ?? null;
                    if (!is_string($label) || trim($label) === '') {
                        throw self::error('metadata', ['%package%' => $package]);
                    }
                }
            }
        }
    }

    private function assertPending(): void
    {
        $workspace = dirname($this->backend);
        if ((new SetupState())->read($workspace) !== SetupState::PENDING
            || (new ModuleMigrationRegistry())->read($workspace) !== []
            || file_exists($this->backend.'/.env.local') || is_link($this->backend.'/.env.local')
            || file_exists($workspace.'/.symsvel/migration-recovery.json') || is_link($workspace.'/.symsvel/migration-recovery.json')
            || !is_file($this->backend.'/bin/console') || is_link($this->backend.'/bin/console')) {
            throw self::error('pending');
        }
    }

    private function assertNative(bool $published): void
    {
        $root = $this->read($this->backend.'/composer.json');
        $lock = $this->read($this->backend.'/composer.lock');
        $locked = array_column($lock['packages'] ?? [], null, 'name');
        $installed = $this->installed();
        $modules = (new ComposerModuleRegistry())->discover($this->backend);
        $inventory = [];
        if ($published) {
            $data = $this->read($this->backend.'/.symsvel/modules.json');
            if (($data['schema'] ?? null) !== 1 || !is_array($data['modules'] ?? null)) {
                throw self::error('native');
            }
            $inventory = array_column($data['modules'], null, 'module');
        }
        if ($this->native === []) throw self::error('native');
        foreach ($this->native as $package) {
            if (!is_string($package) || !preg_match(self::PACKAGE, $package)) throw self::error('native');
            $slug = substr($package, strlen(self::PREFIX));
            if (!isset($root['require'][$package], $modules[$slug], $locked[$package], $installed[$package])
                || !is_string($locked[$package]['version'] ?? null)
                || ($locked[$package]['version'] ?? null) !== ($installed[$package]['version'] ?? null)
                || ($published && ($inventory[$slug]['path'] ?? null) !== $modules[$slug]['path'])) {
                throw self::error('native', ['%package%' => $package]);
            }
        }
        foreach ($this->inactiveNative as $package) {
            if (isset($locked[$package]) || isset($installed[$package])) {
                throw self::error('package', ['%package%' => $package]);
            }
        }
    }

    private function installed(): array
    {
        $data = $this->read($this->backend.'/vendor/composer/installed.json');
        return array_column($data['packages'] ?? $data, null, 'name');
    }

    private function read(string $path): array
    {
        if (!is_file($path) || is_link($path)) throw self::error('native');
        $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) throw self::error('native');
        return $data;
    }

    public static function error(string $key, array $parameters = []): \RuntimeException
    {
        $locale = getenv('LC_ALL') ?: (getenv('LC_MESSAGES') ?: (getenv('LANG') ?: 'en'));
        $locale = preg_match('/^fr(?:$|[_\-.@])/i', $locale) ? 'fr' : 'en';
        $translator = new Translator($locale);
        $translator->setFallbackLocales(['en']);
        $translator->addLoader('array', new ArrayLoader());
        foreach (['en', 'fr'] as $language) {
            $translator->addResource('array', require dirname(__DIR__, 2).'/translations/optional_bootstrap.'.$language.'.php', $language);
        }
        return new \SymSvel\Tooling\Update\WorkspaceOperationException('bootstrap.'.$key, $translator->trans($key, $parameters + ['%package%' => '']));
    }
}
