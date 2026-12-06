<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Installation;

use SymSvel\Tooling\Composer\WorkspaceFileSnapshot;
use SymSvel\Tooling\Module\SvelteModuleSynchronizer;
use SymSvel\Tooling\Update\WorkspaceCleanupRegistry;
use SymSvel\Tooling\Update\ProjectChannel;
use SymSvel\Tooling\Process\PhpCliExecutableResolver;
use SymSvel\Tooling\Process\NativeCommand;
use SymSvel\Tooling\Filesystem\NativeTreeRemoval;
use Symfony\Component\Process\Process;

/** Installs a new interface and its module files as a single operation. */
final class ComponentLifecycleInstaller
{
    public function __construct(
        private readonly ComponentInstaller $installer = new ComponentInstaller(),
        private readonly SvelteModuleSynchronizer $synchronizer = new SvelteModuleSynchronizer(),
    ) {
    }

    public function install(string $backend, string $component): void
    {
        if (!in_array($component, ['bo', 'app', 'front'], true)) {
            throw new \InvalidArgumentException('Unknown component: '.$component);
        }
        $backend = realpath($backend) ?: throw new \RuntimeException('Backend not found.');
        if (basename($backend) !== 'backend' || !is_file($backend.'/composer.json')) {
            throw new \RuntimeException('Invalid backend layout.');
        }
        $workspace = dirname($backend);
        $target = $workspace.'/'.$component;
        if (file_exists($target) || is_link($target)) {
            throw new \RuntimeException('Component already exists: '.$component);
        }
        $transaction = $backend.'/.symsvel/transactions/update-'.bin2hex(random_bytes(12));
        if (!is_dir(dirname($transaction)) && !mkdir(dirname($transaction), 0700, true) && !is_dir(dirname($transaction))) {
            throw new \RuntimeException('Transaction directory unavailable.');
        }
        if (!mkdir($transaction, 0700)) {
            throw new \RuntimeException('Unable to create checkpoint.');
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
                    'Installation snapshot failed; unable to clean up: '.$cleanupFailure->getMessage().'; snapshot : '.$transaction,
                    0,
                    $failure,
                );
            }
            throw $failure;
        }
        $databaseMigrationStarted = false;
        try {
            $this->installer->install($workspace, [$component], null, ProjectChannel::read($backend));
            if ($component === 'app') {
                $manifest = $backend.'/config/symsvel-native-modules.json';
                if (!is_file($manifest) || is_link($manifest)) {
                    throw new \RuntimeException('Native module manifest missing or invalid.');
                }
                $config = json_decode((string) file_get_contents($manifest), true, 512, JSON_THROW_ON_ERROR);
                if (($config['schema'] ?? null) !== 1) {
                    throw new \RuntimeException('Invalid native manifest version.');
                }
                $packages = $config['components']['app'] ?? null;
                if (!is_array($packages) || !array_is_list($packages)) {
                    throw new \RuntimeException('Native App modules not declared.');
                }
                $launcher = $backend.'/scripts/symsvel-composer-transaction.php';
                if (!is_file($launcher) || is_link($launcher)) {
                    throw new \RuntimeException('Composer transaction launcher not found.');
                }
                foreach ($packages as $package) {
                    if (!is_string($package) || preg_match('~^symsvel-framework/module-[a-z][a-z0-9-]*$~D', $package) !== 1) {
                        throw new \RuntimeException('Invalid native App package.');
                    }
                    $require = new Process([PhpCliExecutableResolver::resolve(), $launcher, 'require', $package, '--bootstrap'], $backend);
                    $require->setTimeout(600);
                    $require->run();
                    if (!$require->isSuccessful()) {
                        throw new \RuntimeException('Unable to install native App module: '.trim($require->getErrorOutput() ?: $require->getOutput()));
                    }
                }
            }
            $this->synchronizer->sync($backend);
            // During initial setup, defer all interface builds until the wizard
            // has finished provisioning the database and first administrator.
            if (getenv('SYMSVEL_DEFER_BUILDS') !== '1') {
                $environment = (new InterfaceApiOrigin())->publish($backend, $component)['environment'];
                $build = new Process(NativeCommand::resolve(['npm', 'run', 'build']), $target, $environment);
                $build->setTimeout(600);
                $build->run();
                if (!$build->isSuccessful()) {
                    throw new \RuntimeException('Build after synchronization failed: '.trim($build->getErrorOutput() ?: $build->getOutput()));
                }
            }
            if ($component === 'app') {
                // The initial Setup Wizard executes migrations separately; after
                // a completed setup, the newly installed module needs its tables.
                $stateFile = $workspace.'/.symsvel/setup.json';
                if (is_file($stateFile) && !is_link($stateFile)) {
                    $state = json_decode((string) file_get_contents($stateFile), true, 512, JSON_THROW_ON_ERROR);
                    if (($state['status'] ?? null) === 'completed') {
                        $databaseMigrationStarted = true;
                        $migrate = new Process([PhpCliExecutableResolver::resolve(), 'bin/console', 'symsvel:module:migrations:compile', '--source=composer', '--execute', '--no-interaction'], $backend);
                        $migrate->setTimeout(600);
                        $migrate->run();
                        if (!$migrate->isSuccessful()) {
                            throw new \RuntimeException('Native App module migrations failed: '.trim($migrate->getErrorOutput() ?: $migrate->getOutput()));
                        }
                    }
                }
            }
        } catch (\Throwable $failure) {
            if ($databaseMigrationStarted) {
                // Database changes are outside WorkspaceFileSnapshot. Never roll back
                // Composer/module sources while migrations may have been applied.
                throw new \RuntimeException(
                    'App installation interrupted during migrations; sources and checkpoint retained for diagnosis and recovery. Do not retry automatically. Checkpoint: '.$transaction,
                    0,
                    $failure,
                );
            }
            $errors = [];
            if (is_dir($target) && !is_link($target)) {
                try {
                    NativeTreeRemoval::remove($target);
                } catch (\Throwable $error) {
                    $errors[] = 'Component removal: '.$error->getMessage();
                }
            }
            try {
                $sources->restore();
            } catch (\Throwable $error) {
                $errors[] = 'Source restoration: '.$error->getMessage();
            }
            if ($errors !== []) {
                throw new \RuntimeException('Installation failed; incomplete rollback: '.implode(' ; ', $errors).'; snapshot : '.$transaction, 0, $failure);
            }
            throw new \RuntimeException('Installation cancelled, previous state restored: '.$failure->getMessage(), 0, $failure);
        }
        $cleanup = new WorkspaceCleanupRegistry($backend);
        $cleanup->enqueue([$transaction]);
        $cleanup->cleanup();
    }
}
