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
            throw WorkspaceDiagnostic::error('back_recorded');
        }
        if (!is_dir($backend.'/.git') || is_link($backend.'/.git')
            || realpath(trim($this->git($backend, ['rev-parse', '--show-toplevel']))) !== $backend) {
            throw WorkspaceDiagnostic::error('back_checkout_missing');
        }
        $origin = trim($this->git($backend, ['remote', 'get-url', 'origin']));
        if (!preg_match('~^(?:https://github\.com/|git@github\.com:|ssh://git@github\.com/)Symsvel-Framework/symsvel-back(?:\.git)?$~iD', $origin)) {
            throw WorkspaceDiagnostic::error('back_origin_unofficial');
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
                throw WorkspaceDiagnostic::error('production_refused');
            }
        }
        $temporary = sys_get_temp_dir().'/symsvel-back-'.bin2hex(random_bytes(16));
        if (!mkdir($temporary, 0700)) {
            throw WorkspaceDiagnostic::error('upstream_back_unavailable');
        }
        try {
            $back = $this->prepare($backend, $temporary.'/upstream-back');
            if (!$workspace) {
                if ($back !== null) {
                    $this->transactions->run($backend, ['update', '--minimal-changes', '--no-interaction'], $progress, backUpdate: $back, lock: $lock);
                } elseif ($progress !== null) {
                    $progress(WorkspaceDiagnostic::message('back_up_to_date').PHP_EOL);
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
            throw WorkspaceDiagnostic::error('back_provenance_missing');
        }
        // Older manifests tracked .env as a native file. Flex and the project
        // own it after creation; drop only that legacy entry from the plan,
        // not from the persisted manifest until the transaction succeeds.
        unset($baseline['files']['.env']);
        foreach (array_keys($baseline['files']) as $path) {
            if (!$this->managed($path)) {
                throw WorkspaceDiagnostic::error('back_protected_path', ['%path%'=>$path]);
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
                    throw WorkspaceDiagnostic::error('back_untrusted_path', ['%path%'=>$path]);
                }
            }
            if (is_link($target) || (file_exists($target) && !is_file($target))) {
                throw WorkspaceDiagnostic::error('back_untrusted_file', ['%path%'=>$path]);
            }
            if (is_file($target)) {
                $hash = hash_file('sha256', $target);
                if ($hash === false) {
                    throw WorkspaceDiagnostic::error('fingerprint_failed', ['%path%'=>$path]);
                }
                $local[$path] = $hash;
            }
        }
        // Back inventories only managed paths, unlike Svelte. Recognize a
        // regular project-owned activated deployment workflow for planning.
        $stub = '.github/workflows/deploy.yml.stub';
        $active = '.github/workflows/deploy.yml';
        if (isset($baseline['files'][$stub], $incoming[$stub]) && !isset($local[$stub])
            && !isset($baseline['files'][$active]) && !isset($incoming[$active])
            && !is_link($backend.'/'.$active) && is_file($backend.'/'.$active)) {
            $hash = hash_file('sha256', $backend.'/'.$active);
            if ($hash === false) {
                throw WorkspaceDiagnostic::error('fingerprint_failed', ['%path%'=>$active]);
            }
            $local[$active] = $hash;
        }
        $preflight = new ComponentUpdatePreflight();
        $plan = $preflight->inspect($baseline['files'], $incoming, $local);
        $preflight->assertSafe($plan);
        $composerPath = $backend.'/composer.json';
        if (is_link($composerPath) || !is_file($composerPath)) {
            throw WorkspaceDiagnostic::error('composer_local_untrusted');
        }
        $current = (string) file_get_contents($composerPath);
        $nativeComposer = $this->git($upstream, ['show', 'HEAD:composer.json']);
        $merged = (new BackendComposerMerge())->merge($baseline['composer'], $nativeComposer, $current, $channel);
        return new BackendNativeUpdatePlan($backend, $upstream, $revision, $incoming, $baseline['files'], $plan, $current, $merged, $nativeComposer);
    }

    private function backend(string $backend): string
    {
        if (is_link($backend)) {
            throw WorkspaceDiagnostic::error('backend_symlink');
        }
        $backend = realpath($backend) ?: throw WorkspaceDiagnostic::error('backend_missing');
        if (basename($backend) !== 'backend' || !is_file($backend.'/composer.json') || is_link($backend.'/composer.json')) {
            throw WorkspaceDiagnostic::error('backend_layout');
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
                throw WorkspaceDiagnostic::error('back_git_entry');
            }
            $path = $parts[2];
            if (!$this->managed($path)) {
                continue;
            }
            if (!in_array($parts[1], ['100644', '100755'], true)) {
                throw WorkspaceDiagnostic::error('back_git_nonregular', ['%path%'=>$path]);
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
