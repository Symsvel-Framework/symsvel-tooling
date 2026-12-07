<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Update;

use SymSvel\Tooling\Filesystem\NativeTreeRemoval;
use Symfony\Component\Process\Process;
use SymSvel\Tooling\Composer\ComposerTransactionRunner;

/** Update the Composer project skeleton, not the runtime packages in vendor/. */
final class BackendNativeUpdater
{
    public function __construct(
        private readonly ComponentNativeSource $source = new ComponentNativeSource(),
        private readonly ComposerTransactionRunner $transactions = new ComposerTransactionRunner(),
    ) {}

    /** Called once, while Composer's exact source checkout is still available. */
    public function recordInstalled(string $backend): void
    {
        $backend = $this->backend($backend);
        $manifest = new ComponentManifest($backend);
        if ($manifest->get('back') !== null) {
            throw new \RuntimeException('Native Back provenance already recorded.');
        }
        if (!is_dir($backend.'/.git') || is_link($backend.'/.git')
            || realpath(trim($this->git($backend, ['rev-parse', '--show-toplevel']))) !== $backend) {
            throw new \RuntimeException('Back source checkout missing: Composer must retain native Git metadata.');
        }
        $origin = trim($this->git($backend, ['remote', 'get-url', 'origin']));
        if (!preg_match('~^(?:https://github\.com/|git@github\.com:|ssh://git@github\.com/)Symsvel-Framework/symsvel-back(?:\.git)?$~iD', $origin)) {
            throw new \RuntimeException('Unofficial Back provenance.');
        }
        $revision = trim($this->git($backend, ['rev-parse', 'HEAD']));
        $manifest->set('back', $revision, $this->nativeFiles($backend), $this->git($backend, ['show', 'HEAD:composer.json']));
        // The CLI alone removes the upstream Git in its freshly created directory.
        // The recorder never removes Git metadata from a caller's checkout.
    }

    /** @param null|callable(string):void $progress */
    public function update(string $backend, ?callable $progress = null): void
    {
        $this->run($backend, $progress, false);
    }

    /** The argument-free CLI update: one transaction for all installed components. */
    public function updateWorkspace(string $backend, ?callable $progress = null): void
    {
        $this->run($backend, $progress, true);
    }

    /** @param null|callable(string):void $progress */
    private function run(string $backend, ?callable $progress, bool $workspace): void
    {
        $backend = $this->backend($backend);
        WorkspaceTransactionLock::run($backend, function (WorkspaceTransactionLock $lock) use ($backend, $progress, $workspace): void {
            $this->runLocked($backend, $progress, $workspace, $lock);
        });
    }

    private function runLocked(string $backend, ?callable $progress, bool $workspace, WorkspaceTransactionLock $lock): void
    {
        if ($workspace) {
            $dotenv = new \Symfony\Component\Dotenv\Dotenv();
            $values = [];
            foreach (['.env', '.env.local'] as $name) {
                $path = $backend.'/'.$name;
                if (is_file($path)) {
                    $values = array_replace($values, $dotenv->parse((string) file_get_contents($path), $path));
                }
            }
            $environment = $_SERVER['APP_ENV'] ?? $_ENV['APP_ENV'] ?? (getenv('APP_ENV') ?: ($values['APP_ENV'] ?? 'dev'));
            if ($environment === 'prod' || ($values['APP_ENV'] ?? null) === 'prod') {
                throw new \RuntimeException('Updates forbidden in production.');
            }
        }
        $temporary = sys_get_temp_dir().'/symsvel-back-'.bin2hex(random_bytes(16));
        if (!mkdir($temporary, 0700)) {
            throw new \RuntimeException('Upstream Back directory unavailable.');
        }
        try {
            $back = $this->prepare($backend, $temporary.'/upstream-back');
            if (!$workspace) {
                if ($back !== null) {
                    $this->transactions->run($backend, ['update', '--minimal-changes', '--no-interaction'], $progress, backUpdate: $back, lock: $lock);
                } elseif ($progress !== null) {
                    $progress('Back is already up to date.'.PHP_EOL);
                }
                return;
            }

            // Every native conflict must be detected before Composer changes
            // dependencies, migrations, sources or any component runtime.
            $interfaces = (new WorkspaceNativePreparation(new ComponentNativePreparation($this->source)))
                ->prepare($backend, $temporary);
            $this->transactions->run($backend, ['update', '--no-interaction'], $progress,
                backUpdate: $back, interfaceUpdates: $interfaces, lock: $lock);
        } finally {
            NativeTreeRemoval::remove($temporary);
        }
    }

    /** Read-only Back preflight shared by the targeted and workspace updates. */
    private function prepare(string $backend, string $upstream): ?BackendNativeUpdatePlan
    {
        $channel = ProjectChannel::read($backend);
        $baseline = (new ComponentManifest($backend))->get('back');
        if ($baseline === null || !is_string($baseline['composer'] ?? null)) {
            throw new \RuntimeException('Native Back provenance missing: automatic update refused.');
        }
        // Older manifests tracked .env as a native file. Flex and the project
        // own it after creation; drop only that legacy entry from the plan,
        // not from the persisted manifest until the transaction succeeds.
        unset($baseline['files']['.env']);
        foreach (array_keys($baseline['files']) as $path) {
            if (!$this->managed($path)) {
                throw new \RuntimeException('Protected Back path in provenance: '.$path);
            }
        }
        $revision = $this->source->fetch('back', $upstream, $channel);
        if ($revision === $baseline['revision']) {
            return null;
        }
        $incoming = $this->nativeFiles($upstream);
        $local = [];
        foreach (array_unique([...array_keys($baseline['files']), ...array_keys($incoming)]) as $path) {
            $target = $backend.'/'.$path;
            for ($parent = dirname($target); $parent !== $backend; $parent = dirname($parent)) {
                if (is_link($parent) || is_file($parent)) {
                    throw new \RuntimeException('Untrusted Back path: '.$path);
                }
            }
            if (is_link($target) || (file_exists($target) && !is_file($target))) {
                throw new \RuntimeException('Untrusted Back file: '.$path);
            }
            if (is_file($target)) {
                $hash = hash_file('sha256', $target);
                if ($hash === false) {
                    throw new \RuntimeException('Unable to compute local fingerprint: '.$path);
                }
                $local[$path] = $hash;
            }
        }
        $preflight = new ComponentUpdatePreflight();
        $plan = $preflight->inspect($baseline['files'], $incoming, $local);
        $preflight->assertSafe($plan);
        $composerPath = $backend.'/composer.json';
        if (is_link($composerPath) || !is_file($composerPath)) {
            throw new \RuntimeException('Untrusted local composer.json.');
        }
        $current = (string) file_get_contents($composerPath);
        $nativeComposer = $this->git($upstream, ['show', 'HEAD:composer.json']);
        $merged = (new BackendComposerMerge())->merge($baseline['composer'], $nativeComposer, $current, $channel);
        return new BackendNativeUpdatePlan($backend, $upstream, $revision, $incoming, $baseline['files'], $plan, $current, $merged, $nativeComposer);
    }

    private function backend(string $backend): string
    {
        if (is_link($backend)) {
            throw new \RuntimeException('Symlinked backend refused.');
        }
        $backend = realpath($backend) ?: throw new \RuntimeException('Backend not found.');
        if (basename($backend) !== 'backend' || !is_file($backend.'/composer.json') || is_link($backend.'/composer.json')) {
            throw new \RuntimeException('Invalid backend layout.');
        }
        return $backend;
    }

    /** @return array<string, string> */
    private function nativeFiles(string $checkout): array
    {
        $result = [];
        foreach (explode("\0", $this->git($checkout, ['ls-tree', '-r', '-z', 'HEAD'])) as $entry) {
            if ($entry === '') {
                continue;
            }
            if (!preg_match('/^([0-9]+) blob [a-f0-9]+\t(.+)$/sD', $entry, $parts)) {
                throw new \RuntimeException('Unsupported native Back Git entry.');
            }
            $path = $parts[2];
            if (!$this->managed($path)) {
                continue;
            }
            if (!in_array($parts[1], ['100644', '100755'], true)) {
                throw new \RuntimeException('Non-regular native Back Git file: '.$path);
            }
            $result[$path] = hash('sha256', $this->git($checkout, ['show', 'HEAD:'.$path]));
        }
        ksort($result);
        return $result;
    }

    private function managed(string $path): bool
    {
        if ($path === '' || str_contains($path, '\\') || str_contains($path, "\0")) {
            return false;
        }
        foreach (explode('/', $path) as $segment) {
            if (in_array($segment, ['', '.', '..'], true)) {
                return false;
            }
        }
        $first = explode('/', $path, 2)[0];
        return !in_array($first, ['.git', '.symsvel', 'vendor', 'var', 'secrets', 'backups', 'auth.json', 'composer.json', 'composer.lock', 'symfony.lock', '.env', '.env.local', '.env.local.php', '.env.prod.local.php'], true)
            && !preg_match('~^\.env\..*\.local(?:\.php)?$~D', $path)
            && !str_starts_with($path, 'public/bundles/')
            && !str_starts_with($path, 'config/secrets/');
    }

    private function git(string $checkout, array $arguments): string
    {
        $process = new Process(['git', ...$arguments], $checkout);
        $process->setTimeout(300);
        $process->mustRun();
        return $process->getOutput();
    }
}
