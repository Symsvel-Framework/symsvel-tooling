<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Installation;

use SymSvel\Tooling\Update\WorkspaceDiagnostic;

use SymSvel\Tooling\Composer\WorkspaceFileSnapshot;
use SymSvel\Tooling\Composer\ComposerTransactionRunner;
use SymSvel\Tooling\Update\WorkspaceTransactionLock;
use SymSvel\Tooling\Update\WorkspaceRecoveryRequired;
use SymSvel\Tooling\Module\SvelteModuleSynchronizer;
use SymSvel\Tooling\Update\WorkspaceCleanupRegistry;
use SymSvel\Tooling\Update\ProjectChannel;
use SymSvel\Tooling\Process\NativeCommand;
use SymSvel\Tooling\Filesystem\NativeTreeRemoval;
use Symfony\Component\Process\Process;

/** Installs a new interface and its module files as a single operation. */
final class ComponentLifecycleInstaller
{
    public function __construct(
        private readonly ComponentInstaller $installer = new ComponentInstaller(),
        private readonly SvelteModuleSynchronizer $synchronizer = new SvelteModuleSynchronizer(),
        private readonly ComposerTransactionRunner $transactions = new ComposerTransactionRunner(),
    ) {
    }

    public function install(string $backend, string $component): void
    {
        if (!in_array($component, ['bo', 'app', 'front'], true)) {
            throw WorkspaceDiagnostic::argument('unknown_component', ['%component%'=>$component]);
        }
        $backend = realpath($backend) ?: throw WorkspaceDiagnostic::error('backend_missing');
        if (basename($backend) !== 'backend' || !is_file($backend.'/composer.json')) {
            throw WorkspaceDiagnostic::error('backend_layout');
        }
        WorkspaceTransactionLock::run($backend, function (WorkspaceTransactionLock $lock) use ($backend, $component): void {
            $this->installLocked($backend, $component, $lock);
        });
    }

    private function installLocked(string $backend, string $component, WorkspaceTransactionLock $lock): void
    {
        $workspace = dirname($backend);
        $target = $workspace.'/'.$component;
        if (file_exists($target) || is_link($target)) {
            throw WorkspaceDiagnostic::error('component_exists', ['%component%'=>$component]);
        }
        $transaction = $backend.'/.symsvel/transactions/update-'.bin2hex(random_bytes(12));
        if (!is_dir(dirname($transaction)) && !mkdir(dirname($transaction), 0700, true) && !is_dir(dirname($transaction))) {
            throw WorkspaceDiagnostic::error('transaction_directory');
        }
        if (!mkdir($transaction, 0700)) {
            throw WorkspaceDiagnostic::error('checkpoint_create');
        }
        $sources = new WorkspaceFileSnapshot($backend, $transaction);
        try {
            $sources->capture();
        } catch (\Throwable $failure) {
            // No component has been installed yet; discard the partial checkpoint.
            try {
                $cleanup = new WorkspaceCleanupRegistry($backend);
                $cleanup->enqueue([$transaction]);
                $result = $cleanup->cleanup();
                if ($result['remaining'] > 0) {
                    throw new \RuntimeException(implode(' ; ', $result['errors']));
                }
            } catch (\Throwable $cleanupFailure) {
                throw new \RuntimeException(
                    WorkspaceDiagnostic::message('installation_snapshot_cleanup', ['%detail%'=>WorkspaceDiagnostic::format($cleanupFailure), '%checkpoint%'=>$transaction]),
                    0,
                    $failure,
                );
            }
            throw $failure;
        }
        $componentFinalized = false;
        try {
            $this->installer->install($workspace, [$component], null, ProjectChannel::read($backend));
            if ($component === 'app') {
                $manifest = $backend.'/config/symsvel-native-modules.json';
                if (!is_file($manifest) || is_link($manifest)) {
                    throw WorkspaceDiagnostic::error('app_manifest_missing');
                }
                $config = json_decode((string) file_get_contents($manifest), true, 512, JSON_THROW_ON_ERROR);
                if (($config['schema'] ?? null) !== 1) {
                    throw WorkspaceDiagnostic::error('app_manifest_version');
                }
                $packages = $config['components']['app'] ?? null;
                if (!is_array($packages) || !array_is_list($packages)) {
                    throw WorkspaceDiagnostic::error('app_modules_missing');
                }
                foreach ($packages as $package) {
                    if (!is_string($package) || preg_match('~^symsvel-framework/module-[a-z][a-z0-9-]*$~D', $package) !== 1) {
                        throw WorkspaceDiagnostic::error('app_package_invalid');
                    }
                }
                if ($packages !== []) {
                    // One native bootstrap transaction, under the already held
                    // workspace guard. Do not start a child transaction or
                    // commit dependencies before the last interface build.
                    $this->transactions->run($backend, ['require', ...$packages], bootstrap: true, lock: $lock,
                        completeComponent: function () use ($backend, $component, $target, &$componentFinalized): void {
                            $this->finalizeComponent($backend, $component, $target);
                            $componentFinalized = true;
                        });
                } else {
                    $this->finalizeComponent($backend, $component, $target);
                }
            } else {
                $this->finalizeComponent($backend, $component, $target);
            }
        } catch (\Throwable $failure) {
            if ($failure instanceof WorkspaceRecoveryRequired) {
                // The inner transaction could not certify its state. Keep the
                // new component and both checkpoints for manual recovery.
                throw $failure;
            }
            if ($componentFinalized) {
                // The finalizer succeeded, but an error occurred after it.
                // Do not undo only sources after Composer may have committed.
                throw new WorkspaceRecoveryRequired(WorkspaceDiagnostic::format($failure), 0, $failure);
            }
            $errors = [];
            if (is_dir($target) && !is_link($target)) {
                try {
                    NativeTreeRemoval::remove($target);
                } catch (\Throwable $error) {
                    $errors[] = WorkspaceDiagnostic::message('component_removal', ['%detail%'=>WorkspaceDiagnostic::format($error)]);
                }
            }
            try {
                $sources->restore();
            } catch (\Throwable $error) {
                $errors[] = WorkspaceDiagnostic::message('source_restoration', ['%detail%'=>WorkspaceDiagnostic::format($error)]);
            }
            if ($errors !== []) {
                throw new WorkspaceRecoveryRequired(WorkspaceDiagnostic::message('installation_rollback_incomplete', ['%errors%'=>implode(' ; ', $errors), '%checkpoint%'=>$transaction]), 0, $failure);
            }
            throw WorkspaceDiagnostic::error('installation_rollback_restored', ['%detail%'=>WorkspaceDiagnostic::format($failure)], $failure);
        }
        $cleanup = new WorkspaceCleanupRegistry($backend);
        $cleanup->enqueue([$transaction]);
        $cleanup->cleanup();
    }

    private function finalizeComponent(string $backend, string $component, string $target): void
    {
        $this->synchronizer->sync($backend);
        // Initial setup owns its builds when explicitly deferred.
        if (getenv('SYMSVEL_DEFER_BUILDS') !== '1') {
            $environment = (new InterfaceApiOrigin())->publish($backend, $component)['environment'];
            $build = new Process(NativeCommand::resolve(['npm', 'run', 'build']), $target, $environment);
            $build->setTimeout(600);
            $build->run();
            if (!$build->isSuccessful()) {
                throw new \RuntimeException('Build after synchronization failed: '.trim($build->getErrorOutput() ?: $build->getOutput()));
            }
        }
    }
}
