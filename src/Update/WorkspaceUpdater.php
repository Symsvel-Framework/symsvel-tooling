<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Update;

use SymSvel\Tooling\Process\PhpCliExecutableResolver;
use SymSvel\Tooling\Process\NativeCommand;
use SymSvel\Tooling\Installation\InterfaceApiOrigin;
use Symfony\Component\Process\Process;
use SymSvel\Tooling\Composer\ComposerTransactionSnapshot;
use SymSvel\Tooling\Composer\WorkspaceFileSnapshot;
use SymSvel\Tooling\Installation\LocalDeveloperDocumentationRefresher;

final class WorkspaceUpdater
{
    /** @param null|callable(list<string>, string):void $runner */
    public function __construct(private readonly mixed $runner = null, private readonly bool $snapshotWithRunner = false, private readonly ?string $databaseUrl = null, private readonly ?WorkspaceNativePreparation $nativePreparation = null, private readonly LocalDeveloperDocumentationRefresher $docsRefresher = new LocalDeveloperDocumentationRefresher())
    {
    }

    /** @param null|callable(string):void $progress */
    public function update(string $backendDir, string $environment, ?callable $progress = null): void
    {
        if (!in_array($environment, ['dev', 'test', 'prod'], true)) {
            throw new \InvalidArgumentException('Unsupported environment: '.$environment);
        }
        if ($environment === 'prod') {
            throw new \RuntimeException('Updates forbidden in production.');
        }
        if (basename($backendDir) !== 'backend' || !is_file($backendDir.'/composer.json')) {
            throw new \RuntimeException('The Symfony backend must be in backend/ with composer.json.');
        }
        if ($environment === 'dev') {
            $manifest = json_decode((string) file_get_contents($backendDir.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
            foreach (['symsvel-framework/core', 'symsvel-framework/tooling'] as $package) {
                $constraint = $manifest['require'][$package] ?? null;
                if (!is_string($constraint) || str_contains($constraint, 'dev-') || str_contains($constraint, '@dev')) {
                    throw new \RuntimeException('Dev mode: '.$package.' must use a stable release constraint in composer.json (currently '.($constraint ?? 'missing').').');
                }
            }
        }
        $root = dirname($backendDir);
        // Validate the database configuration before creating any checkpoints.
        // A missing DATABASE_URL must leave the workspace untouched.
        $effectiveDatabaseUrl = $this->resolveDatabaseUrl($backendDir, $environment);
        if (($this->runner === null || $this->snapshotWithRunner)
            && (!is_string($effectiveDatabaseUrl) || $effectiveDatabaseUrl === '')) {
            throw new \RuntimeException('BACK / DB: explicit DATABASE_URL required to guarantee rollback; update cancelled before Composer.');
        }
        // A missing original lock must fail before capturing Git or runtime state.
        if (($this->runner === null || $this->snapshotWithRunner)
            && !is_file($backendDir.'/composer.lock')) {
            throw new \RuntimeException('BACK: initial composer.lock required for rollback.');
        }
        // All native component conflicts are checked before Composer or npm can mutate
        // the workspace. Upstream sources live in a private transaction checkpoint.
        $nativeCheckpoint = $backendDir.'/.symsvel/transactions/native-'.bin2hex(random_bytes(12));
        if (!mkdir($nativeCheckpoint, 0700, true) && !is_dir($nativeCheckpoint)) {
            throw new \RuntimeException('Unable to create native checkpoint: '.$nativeCheckpoint);
        }
        try {
            $prepared = ($this->nativePreparation ?? new WorkspaceNativePreparation())->prepare($backendDir, $nativeCheckpoint);
        } catch (\Throwable $failure) {
            throw new \RuntimeException('Global native preflight failed: '.$failure->getMessage().'; checkpoint retained: '.$nativeCheckpoint, 0, $failure);
        }
        $composerSnapshot = null;
        $workspaceSnapshot = null;
        $composerCheckpoint = null;
        if ($this->runner === null || $this->snapshotWithRunner) {
            $composerSnapshot = new ComposerTransactionSnapshot();
            $composerCheckpoint = $composerSnapshot->begin($backendDir);
            $workspaceSnapshot = new WorkspaceFileSnapshot($backendDir, $composerCheckpoint);
            try {
                $workspaceSnapshot->capture();
            } catch (\Throwable $failure) {
                throw new \RuntimeException('BACK / Incomplete source snapshot: '.$failure->getMessage().'; backup retained: '.$composerCheckpoint, 0, $failure);
            }
        }
        $vendorSnapshot = null;
        $runtimeSnapshots = [];
        $runtimeTransaction = null;
        if ($this->runner === null || $this->snapshotWithRunner) {
            $runtimeTransaction = $backendDir.'/.symsvel/transactions/update-'.bin2hex(random_bytes(12));
            $vendorSnapshot = new RuntimeArtifactSnapshot($backendDir, $runtimeTransaction.'/backend', ['vendor']);
            try {
                $vendorSnapshot->capture();
            } catch (\Throwable $failure) {
                throw new \RuntimeException('BACK / Vendor snapshot failed: '.$failure->getMessage().'; backup retained: '.$runtimeTransaction, 0, $failure);
            }
            foreach (['bo', 'app', 'front'] as $component) {
                $directory = $root.'/'.$component;
                if (!is_dir($directory)) {
                    continue;
                }
                $snapshot = new RuntimeArtifactSnapshot($directory, $runtimeTransaction.'/'.$component);
                try {
                    $snapshot->capture();
                    $runtimeSnapshots[$component] = $snapshot;
                } catch (\Throwable $failure) {
                    // Snapshot capture failed before any update command. Preserve the
                    // incomplete checkpoint for diagnosis rather than claiming cleanup.
                    throw new \RuntimeException(
                        'Initial runtime snapshot failed ['.strtoupper($component).'] : '.$failure->getMessage().
                        '; operation cancelled before Composer; backups retained: '.$runtimeTransaction,
                        0,
                        $failure,
                    );
                }
            }
        }
        $databaseBackup = null;
        $databaseCheckpoint = null;
        if ($this->runner === null || $this->snapshotWithRunner) {
            $databaseBackup = new WorkspaceDatabaseBackup();
            try {
                $databaseCheckpoint = $databaseBackup->capture($backendDir, $effectiveDatabaseUrl);
            } catch (\Throwable $failure) {
                throw new \RuntimeException('BACK / Database snapshot failed: '.$failure->getMessage().'; update cancelled before Composer.', 0, $failure);
            }
        }
        $componentInProgress = 'BACK';
        $stepInProgress = 'Composer update';
        try {
        if ($progress !== null) {
            $progress('Backend: Composer update (Core + Tooling)…');
        }
        $this->run(['composer', 'update', 'symsvel-framework/core', 'symsvel-framework/tooling', '--with-all-dependencies', '--no-interaction', '--no-scripts', '--no-plugins'], $backendDir);
        $stepInProgress = 'Publishing Composer hooks';
        $this->installComposerHooks($backendDir, $progress);
        $componentInProgress = 'WORKSPACE';
        $stepInProgress = 'Global native apply';
        (new WorkspaceNativeApply())->apply($backendDir, $prepared);
        // Host upgrades may add native system strings. Rebuild the Composer
        // ownership inventory after applying host sources and before Svelte builds.
        // The existing workspace/database snapshots cover this entire stage.
        if (is_file($backendDir.'/bin/console')) {
            $componentInProgress = 'BACK';
            $stepInProgress = 'Synchronizing Svelte dictionaries';
            $this->run([PhpCliExecutableResolver::resolve(), 'bin/console', 'symsvel:module:sync', '--source=composer', '--no-interaction'], $backendDir);
            if ($effectiveDatabaseUrl !== null && is_file($backendDir.'/vendor/symsvel-framework/module-languages/back/src/LanguagesBundle.php')) {
                $stepInProgress = 'Persisting translations';
                $this->run([PhpCliExecutableResolver::resolve(), 'bin/console', 'symsvel:languages:translations:sync', '--no-interaction'], $backendDir);
            }
        }
        foreach (['bo', 'app', 'front'] as $component) {
            $componentInProgress = strtoupper($component);
            $directory = $root.'/'.$component;
            if (!isset($prepared[$component])) {
                if ($progress !== null) {
                    $progress(strtoupper($component).' : missing, skipped.');
                }
                continue;
            }
            if ($progress !== null) {
                $progress(strtoupper($component).' : npm installation…');
            }
            $stepInProgress = 'npm ci';
            $this->run(['npm', 'ci'], $directory);
            if ($progress !== null) {
                $progress(strtoupper($component).' : build…');
            }
            $stepInProgress = 'Build Svelte';
            $this->run(['npm', 'run', 'build'], $directory);
            if ($progress !== null) {
                $progress(strtoupper($component).' : completed.');
            }
        }
        } catch (\Throwable $failure) {
            $rollbackErrors = [];
            foreach (array_reverse($runtimeSnapshots, true) as $component => $snapshot) {
                try {
                    $snapshot->restore();
                } catch (\Throwable $recovery) {
                    $rollbackErrors[] = strtoupper($component).' / npm-build : '.$recovery->getMessage();
                }
            }
            if ($composerSnapshot !== null && $composerCheckpoint !== null && $workspaceSnapshot !== null) {
                // Recovery steps are independent: a failed vendor reinstall must
                // never prevent the source files from being restored.
                try {
                    $composerSnapshot->restoreManifests($backendDir, $composerCheckpoint);
                } catch (\Throwable $recovery) {
                    $rollbackErrors[] = 'BACK / Composer manifests: '.$recovery->getMessage();
                }
                if ($vendorSnapshot !== null) {
                    try {
                        $vendorSnapshot->restore();
                    } catch (\Throwable $recovery) {
                        $rollbackErrors[] = 'BACK / vendor : '.$recovery->getMessage();
                    }
                }
                try {
                    $workspaceSnapshot->restore();
                } catch (\Throwable $recovery) {
                    $rollbackErrors[] = 'BACK / source files: '.$recovery->getMessage();
                }
            }
            if ($databaseBackup !== null && $databaseCheckpoint !== null && is_string($effectiveDatabaseUrl)) {
                try {
                    $databaseBackup->restore($effectiveDatabaseUrl, $databaseCheckpoint);
                } catch (\Throwable $recovery) {
                    $rollbackErrors[] = 'BACK / DB: '.$recovery->getMessage().'; checkpoint retained: '.$databaseCheckpoint['path'];
                }
            }
            $rollbackStatus = $rollbackErrors === []
                ? ($composerSnapshot === null
                    ? 'Native sources and npm/build artifacts: Composer and database rollback not guaranteed.'
                    : 'npm/build, vendor, native sources and database restored.')
                : 'Incomplete rollback: '.implode(' ; ', $rollbackErrors).'. Global rollback not guaranteed.';
            throw new \RuntimeException(
                sprintf('Update failed [%s / %s]: %s. %s', $componentInProgress, $stepInProgress, $failure->getMessage(), $rollbackStatus),
                0,
                $failure,
            );
        }
        // The update is committed. Cleanup must never be reported as a transaction failure.
        // Register checkpoints BEFORE deleting anything so cron can retry interrupted cleanup.
        $cleanupPaths = [$nativeCheckpoint];
        if ($databaseCheckpoint !== null) {
            $cleanupPaths[] = $databaseCheckpoint['path'];
        }
        if ($composerCheckpoint !== null) {
            $cleanupPaths[] = $composerCheckpoint;
        }
        if ($runtimeTransaction !== null) {
            $cleanupPaths[] = $runtimeTransaction;
        }
        if ($cleanupPaths !== []) {
            $cleanup = new WorkspaceCleanupRegistry($backendDir);
            try {
                $cleanup->enqueue($cleanupPaths);
                $result = $cleanup->cleanup();
                if ($result['errors'] !== [] && $progress !== null) {
                    $progress('WARNING: update succeeded, cleanup deferred (symsvel:cleanup) : '.implode(' ; ', $result['errors']));
                }
            } catch (\Throwable $cleanupFailure) {
                if ($progress !== null) {
                    $progress('WARNING: update succeeded, cleanup not registered : '.$cleanupFailure->getMessage().'; checkpoints retained: '.implode(', ', $cleanupPaths));
                }
            }
        }
        // The global update has committed; refresh developer-only docs after
        // the module/component sources have reached their final state.
        $this->docsRefresher->afterSuccess($backendDir, $progress);
        if ($progress !== null) {
            $progress('All present components have been processed.');
        }
    }


    /**
     * Resolve the same environment-specific Dotenv layers used by Symfony.
     * Explicit constructor injection remains available for isolated tests.
     */
    private function resolveDatabaseUrl(string $backendDir, string $environment): ?string
    {
        if ($this->databaseUrl !== null) {
            return $this->databaseUrl;
        }
        $external = $_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? getenv('DATABASE_URL');
        if (is_string($external) && $external !== '') {
            return $external;
        }
        if (!class_exists(\Symfony\Component\Dotenv\Dotenv::class)) {
            return null;
        }
        $dotenv = new \Symfony\Component\Dotenv\Dotenv();
        $values = [];
        foreach (['.env', '.env.local', '.env.'.$environment, '.env.'.$environment.'.local'] as $file) {
            if ($environment === 'test' && $file === '.env.local') {
                continue;
            }
            $path = $backendDir.'/'.$file;
            if (!is_file($path)) {
                continue;
            }
            $parsed = $dotenv->parse((string) file_get_contents($path), $path);
            $values = array_replace($values, $parsed);
        }
        $url = $values['DATABASE_URL'] ?? null;
        return is_string($url) && $url !== '' ? $url : null;
    }

    /** Publish the framework-managed Composer hook without replacing application scripts. */
    private function installComposerHooks(string $backendDir, ?callable $progress): void
    {
        $source = dirname(__DIR__, 2).'/assets/symsvel-module-sync.php';
        if (!is_file($source)) {
            return;
        }
        $manifestPath = $backendDir.'/composer.json';
        $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($manifest)) {
            throw new \RuntimeException('Invalid composer.json.');
        }
        $hook = '@php scripts/symsvel-module-sync.php';
        foreach (['post-install-cmd', 'post-update-cmd'] as $event) {
            $commands = $manifest['scripts'][$event] ?? [];
            if (!is_array($commands) || array_is_list($commands) === false) {
                throw new \RuntimeException('Incompatible Composer scripts: '.$event);
            }
            if (!in_array($hook, $commands, true)) {
                $commands[] = $hook;
            }
            $manifest['scripts'][$event] = $commands;
        }
        $destinationDir = $backendDir.'/scripts';
        $destination = $destinationDir.'/symsvel-module-sync.php';
        $existing = is_file($destination) ? file_get_contents($destination) : null;
        $expected = file_get_contents($source);
        (new \SymSvel\Tooling\Composer\ComposerInterfaceHookPublisher())->publish($backendDir);
        $encoded = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        if (!is_dir($destinationDir) && !mkdir($destinationDir, 0775, true) && !is_dir($destinationDir)) {
            throw new \RuntimeException('Unable to create '.$destinationDir);
        }
        if ($existing === null && file_put_contents($destination, $expected) === false) {
            throw new \RuntimeException('Unable to publish '.$destination);
        }
        if (file_get_contents($manifestPath) !== $encoded && file_put_contents($manifestPath, $encoded) === false) {
            throw new \RuntimeException('Unable to update composer.json.');
        }
        // Publish the opt-in transaction entrypoint alongside the existing sync hook.
        $transactionSource = dirname(__DIR__, 2).'/assets/symsvel-composer-transaction.php';
        $transactionDestination = $destinationDir.'/symsvel-composer-transaction.php';
        if (is_file($transactionSource)) {
            $transactionExpected = file_get_contents($transactionSource);
            $transactionExisting = is_file($transactionDestination) ? file_get_contents($transactionDestination) : null;
            if ($transactionExisting !== null && $transactionExisting !== $transactionExpected) {
                throw new \RuntimeException('Locally modified SymSvel transaction script: '.$transactionDestination);
            }
            if ($transactionExisting === null && file_put_contents($transactionDestination, $transactionExpected) === false) {
                throw new \RuntimeException('Unable to publish '.$transactionDestination);
            }
        }
        if ($progress !== null) {
            $progress('Backend: SymSvel Composer hooks installed.');
        }
    }

    /** @param list<string> $command */
    private function run(array $command, string $cwd): void
    {
        if ($this->runner !== null) {
            ($this->runner)($command, $cwd);
            return;
        }
        $environment = $command === ['npm', 'run', 'build']
            ? (new InterfaceApiOrigin())->publish(dirname($cwd).'/backend', basename($cwd))['environment']
            : [];
        $process = new Process(NativeCommand::resolve($command), $cwd, $environment);
        $process->setTimeout(900);
        $process->run();
        if (!$process->isSuccessful()) {
            throw new \RuntimeException(sprintf('%s : %s', implode(' ', $command), trim($process->getErrorOutput()) ?: trim($process->getOutput())));
        }
    }
}
