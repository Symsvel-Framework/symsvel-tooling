<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Update;

use SymSvel\Tooling\Process\NativeCommand;
use SymSvel\Tooling\Installation\InterfaceApiOrigin;
use Symfony\Component\Process\Process;
use SymSvel\Tooling\Composer\WorkspaceFileSnapshot;
use SymSvel\Tooling\Module\SvelteModuleSynchronizer;

/** Transactional native-file updates; project Git is never modified. */
final class ComponentUpdater
{
    public function __construct(
        private readonly SvelteModuleSynchronizer $synchronizer = new SvelteModuleSynchronizer(),
        private readonly ComponentNativeSource $native = new ComponentNativeSource(),
        private readonly ComponentUpdatePreflight $preflight = new ComponentUpdatePreflight(),
        private readonly LegacyComponentBaseline $legacy = new LegacyComponentBaseline(),
        private readonly ComponentNativeFileApplier $applier = new ComponentNativeFileApplier(),
    ) {
    }

    /** @param null|callable(string):void $progress */
    public function update(string $backend, string $component, ?callable $progress = null): void
    {
        if (!in_array($component, ['bo', 'app', 'front'], true)) {
            throw new \InvalidArgumentException('Unknown component: '.$component);
        }
        $backend = realpath($backend) ?: throw new \RuntimeException('Backend not found.');
        if (basename($backend) !== 'backend' || !is_file($backend.'/composer.json')) {
            throw new \RuntimeException('Invalid backend layout.');
        }
        WorkspaceTransactionLock::run($backend, function (WorkspaceTransactionLock $lock) use ($backend, $component, $progress): void {
            $this->updateLocked($backend, $component, $progress);
        });
    }

    private function updateLocked(string $backend, string $component, ?callable $progress): void
    {
        $directory = dirname($backend).'/'.$component;
        if (is_link($directory) || !is_dir($directory)) {
            throw new \RuntimeException('Component missing or symlinked: '.$component);
        }
        $manifest = new ComponentManifest($backend);

        $transactionRoot = $backend.'/.symsvel/transactions';
        // A checkpoint must never escape the backend through a redirected parent.
        foreach ([$backend.'/.symsvel', $transactionRoot] as $parent) {
            if (is_link($parent) || (file_exists($parent) && !is_dir($parent))) {
                throw new \RuntimeException('Untrusted transaction directory: '.$parent);
            }
        }
        $transaction = $transactionRoot.'/update-'.bin2hex(random_bytes(12));
        if (!is_dir(dirname($transaction)) && !mkdir(dirname($transaction), 0700, true) && !is_dir(dirname($transaction))) {
            throw new \RuntimeException('Transaction directory unavailable.');
        }
        if (!mkdir($transaction, 0700)) {
            throw new \RuntimeException('Unable to create checkpoint.');
        }
        try {
            $upstream = $transaction.'/upstream';
            $prepared = (new ComponentNativePreparation($this->native, $this->preflight, $this->legacy))
                ->prepare($backend, $component, $upstream, ProjectChannel::read($backend));
            $revision = $prepared['revision'];
            $incoming = $prepared['incoming'];
            $plan = $prepared['plan'];
            $baselineFiles = $prepared['baseline'];
        } catch (\Throwable $failure) {
            // Preflight has not modified the workspace. Discard only its checkpoint.
            // Keep the original failure if cleanup succeeds; report both otherwise.
            try {
                $cleanup = new WorkspaceCleanupRegistry($backend);
                $cleanup->enqueue([$transaction]);
                $result = $cleanup->cleanup();
                if ($result['remaining'] > 0) {
                    throw new \RuntimeException(implode(' ; ', $result['errors']));
                }
            } catch (\Throwable $cleanupFailure) {
                throw new \RuntimeException(
                    'Preflight failed; unable to clean up checkpoint: '.$cleanupFailure->getMessage().'; snapshot : '.$transaction,
                    0,
                    $failure,
                );
            }
            throw $failure;
        }

        $sources = new WorkspaceFileSnapshot($backend, $transaction);
        // npm ci reconstructs these directories. Moving the originals into
        // the same-filesystem checkpoint avoids copying a changing npm tree.
        $runtime = new RuntimeArtifactSnapshot($directory, $transaction, moveOnCapture: true);
        try {
            $sources->capture();
            $runtime->capture();
        } catch (\Throwable $failure) {
            // A partially moved runtime must never be discarded if its return
            // to the workspace failed: keep the checkpoint for recovery.
            if ($runtime->hasPendingMoves()) {
                throw new WorkspaceRecoveryRequired(
                    'Runtime capture interrupted, incomplete restoration; backup retained: '.$transaction,
                    0,
                    $failure,
                );
            }
            // No moved runtime remains; sources were read-only snapshots.
            // A partially written snapshot must not be treated as a valid rollback.
            try {
                $cleanup = new WorkspaceCleanupRegistry($backend);
                $cleanup->enqueue([$transaction]);
                $result = $cleanup->cleanup();
                if ($result['remaining'] > 0) {
                    throw new \RuntimeException(implode(' ; ', $result['errors']));
                }
            } catch (\Throwable $cleanupFailure) {
                throw new \RuntimeException(
                    'Snapshot failed; unable to clean up checkpoint: '.$cleanupFailure->getMessage().'; snapshot : '.$transaction,
                    0,
                    $failure,
                );
            }
            throw $failure;
        }
        try {
            $this->applier->apply($directory, $upstream, $plan, $baselineFiles);
            $this->run(['npm', 'ci'], $directory, $progress);
            if ($progress !== null) {
                $progress('['.$component.'] Synchronizing modules'.PHP_EOL);
            }
            $this->synchronizer->sync($backend);
            $this->run(['npm', 'run', 'build'], $directory, $progress);
            $manifest->set($component, $revision, $incoming);
        } catch (\Throwable $failure) {
            $errors = [];
            foreach (['sources' => static fn () => $sources->restore(), 'npm/build' => static fn () => $runtime->restore()] as $name => $restore) {
                try {
                    $restore();
                } catch (\Throwable $error) {
                    $errors[] = $name.' : '.$error->getMessage();
                }
            }
            if ($errors !== []) {
                throw new WorkspaceRecoveryRequired('Incomplete rollback: '.implode(' ; ', $errors).'; snapshot : '.$transaction, 0, $failure);
            }
            // A complete rollback no longer needs its checkpoint. An incomplete
            // rollback retains it above for manual recovery.
            try {
                $cleanup = new WorkspaceCleanupRegistry($backend);
                $cleanup->enqueue([$transaction]);
                $result = $cleanup->cleanup();
                if ($result['remaining'] > 0) {
                    throw new \RuntimeException(implode(' ; ', $result['errors']));
                }
            } catch (\Throwable $cleanupFailure) {
                throw new \RuntimeException(
                    'Rollback restored but checkpoint cleanup failed: '.$cleanupFailure->getMessage().'; snapshot : '.$transaction,
                    0,
                    $failure,
                );
            }
            throw new \RuntimeException('Update cancelled, previous state restored: '.$failure->getMessage(), 0, $failure);
        }
        $cleanup = new WorkspaceCleanupRegistry($backend);
        $cleanup->enqueue([$transaction]);
        $cleanup->cleanup();
    }

    /** @param list<string> $command */
    private function run(array $command, string $cwd, ?callable $progress): void
    {
        if ($progress !== null) {
            $progress('['.basename($cwd).'] '.implode(' ', $command).PHP_EOL);
        }
        $environment = $command === ['npm', 'run', 'build']
            ? (new InterfaceApiOrigin())->publish(dirname($cwd).'/backend', basename($cwd))['environment']
            : [];
        $process = new Process(NativeCommand::resolve($command), $cwd, $environment);
        $process->setTimeout(600);
        $process->mustRun($progress === null ? null : static function (string $type, string $buffer) use ($progress): void {
            $progress($buffer);
        });
        if ($progress !== null) {
            $progress('['.basename($cwd).'] '.implode(' ', $command).' : OK'.PHP_EOL);
        }
    }
}
