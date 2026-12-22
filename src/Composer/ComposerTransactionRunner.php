<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Composer;

use SymSvel\Tooling\Filesystem\LocalMetadata;

use SymSvel\Tooling\Process\PhpCliExecutableResolver;
use SymSvel\Tooling\Process\NativeCommand;
use Symfony\Component\Process\Process;
use SymSvel\Tooling\Update\RuntimeArtifactSnapshot;
use SymSvel\Tooling\Update\BackendNativeUpdatePlan;
use SymSvel\Tooling\Update\WorkspaceNativeApply;
use SymSvel\Tooling\Module\SvelteBuildScopeDetector;
use SymSvel\Tooling\Installation\InterfaceApiOrigin;
use SymSvel\Tooling\Update\ProjectChannel;
use SymSvel\Tooling\Update\WorkspaceDatabaseBackup;
use SymSvel\Tooling\Update\WorkspaceDatabaseEnvironment;
use SymSvel\Tooling\Update\WorkspaceDoctrineConnectionProbe;
use SymSvel\Tooling\Update\WorkspaceSqlIdentity;
use SymSvel\Tooling\Update\WorkspaceSqlClientRouting;
use SymSvel\Tooling\Update\WorkspaceDatabaseRecoveryJournal;
use SymSvel\Tooling\Update\WorkspaceCleanupRegistry;
use SymSvel\Tooling\Update\WorkspaceTransactionLock;
use SymSvel\Tooling\Update\WorkspaceRecoveryRequired;
use SymSvel\Tooling\Update\WorkspaceDiagnostic;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use SymSvel\Tooling\Module\ComposerModuleMigrationCatalog;
use SymSvel\Tooling\Module\ModuleMigrationDiff;
use SymSvel\Tooling\Module\ModuleMigrationRegistry;
use SymSvel\Tooling\Module\ModuleMigrationExecutor;
use SymSvel\Tooling\Installation\SetupState;
use SymSvel\Tooling\Installation\LocalDeveloperDocumentationRefresher;

/**
 * Opt-in Composer transaction runner.
 *
 * A subprocess can be recovered after it exits; native composer require/update/remove
 * cannot be made transactional by a post-update script.
 */
final class ComposerTransactionRunner
{
    public function __construct(
        private readonly ComposerTransactionSnapshot $snapshots = new ComposerTransactionSnapshot(),
        /** @var null|callable(list<string>, string, ?callable):void */
        private readonly mixed $commandRunner = null,
        private readonly LocalDeveloperDocumentationRefresher $docsRefresher = new LocalDeveloperDocumentationRefresher(),
    ) {
    }

    /**
     * @param list<string> $arguments Composer arguments, starting with require/update/remove
     * @param null|callable(string):void $progress
     * @param null|\Closure():void $completeComponent Finalize a newly installed interface before the native bootstrap transaction commits.
     * @param null|array<string, array{revision: string, incoming: array<string, string>, baseline: array<string, string>, plan: array{add: list<string>, replace: list<string>, delete: list<string>, conflicts: list<string>}, upstream: string}> $interfaceUpdates Prepared native plans; null preserves Composer-only behavior.
     */
    public function run(string $backend, array $arguments, ?callable $progress = null, bool $bootstrap = false, ?BackendNativeUpdatePlan $backUpdate = null, ?array $interfaceUpdates = null, bool $optionalBootstrap = false, ?WorkspaceTransactionLock $lock = null, ?\Closure $completeComponent = null): void
    {
        if (!in_array($arguments[0] ?? '', ['require', 'update', 'remove'], true)) {
            throw WorkspaceDiagnostic::argument('unsupported_operation');
        }
        if ($optionalBootstrap && ($bootstrap || $arguments[0] !== 'require' || count($arguments) < 2)) {
            throw OptionalBootstrapGuard::error('operation');
        }
        if ($bootstrap && ($arguments[0] !== 'require' || count($arguments) < 2)) {
            throw WorkspaceDiagnostic::argument('bootstrap_restricted');
        }
        foreach ($arguments as $argument) {
            if (in_array($argument, ['--no-scripts', '--no-plugins', '--working-dir', '-d'], true)
                || str_starts_with($argument, '--working-dir=')) {
                throw WorkspaceDiagnostic::argument('composer_option', ['%option%'=>str_starts_with($argument, '--working-dir=') ? '--working-dir' : $argument]);
            }
        }
        if ($lock === null) {
            WorkspaceTransactionLock::run($backend, function (WorkspaceTransactionLock $held) use ($backend, $arguments, $progress, $bootstrap, $backUpdate, $interfaceUpdates, $optionalBootstrap, $completeComponent): void {
                $this->run($backend, $arguments, $progress, $bootstrap, $backUpdate, $interfaceUpdates, $optionalBootstrap, $held, $completeComponent);
            });
            return;
        }
        $lock->assertHeldFor($backend);
        WorkspaceDiagnostic::prepare();
        if ($completeComponent !== null && !$bootstrap) {
            throw WorkspaceDiagnostic::argument('bootstrap_restricted');
        }
        $backend = realpath($backend) ?: throw WorkspaceDiagnostic::error('backend_missing');
        if ($backUpdate !== null && ($bootstrap || $optionalBootstrap || $arguments[0] !== 'update' || $backUpdate->backend !== $backend)) {
            throw WorkspaceDiagnostic::argument('back_plan');
        }
        if ($interfaceUpdates !== null && ($bootstrap || $optionalBootstrap || $arguments[0] !== 'update')) {
            throw WorkspaceDiagnostic::argument('interface_plans');
        }
        if ($arguments[0] === 'remove') {
            $this->preventNativeModuleRemoval($backend, $arguments);
        }
        $optionalGuard = null;
        if ($bootstrap || $optionalBootstrap) {
            if (!$this->isUnconfiguredWorkspace($backend)) {
                throw WorkspaceDiagnostic::error('bootstrap_pending_only');
            }
            $manifest = $backend.'/config/symsvel-native-modules.json';
            if (!is_file($manifest) || is_link($manifest)) {
                throw WorkspaceDiagnostic::error('native_manifest_missing');
            }
            $configuration = json_decode((string) file_get_contents($manifest), true, 512, JSON_THROW_ON_ERROR);
            $allowed = $configuration['modules'] ?? null;
            if (($configuration['schema'] ?? null) !== 1 || !is_array($allowed) || !array_is_list($allowed)) {
                throw WorkspaceDiagnostic::error('native_manifest_invalid');
            }
            $componentModules = $configuration['components'] ?? [];
            if (!is_array($componentModules)) {
                throw WorkspaceDiagnostic::error('native_components_invalid');
            }
            $allNative = $allowed;
            foreach ($componentModules as $component => $packages) {
                if (!is_string($component) || !in_array($component, ['bo', 'app', 'front'], true)
                    || !is_array($packages) || !array_is_list($packages)) {
                    throw WorkspaceDiagnostic::error('native_components_invalid');
                }
                foreach ($packages as $componentPackage) {
                    if (!is_string($componentPackage) || !preg_match('~^symsvel-framework/module-[a-z][a-z0-9-]*$~D', $componentPackage)) {
                        throw WorkspaceDiagnostic::error('native_package_invalid');
                    }
                }
                array_push($allNative, ...$packages);
                if (is_dir(dirname($backend).'/'.$component)) {
                    array_push($allowed, ...$packages);
                }
            }
            $packages = array_slice($arguments, 1);
            if ($packages === []) {
                throw WorkspaceDiagnostic::error('bootstrap_empty');
            }
            if ($optionalBootstrap) {
                $optionalGuard = new OptionalBootstrapGuard($backend, $allowed, array_values(array_diff($allNative, $allowed)));
                $optionalGuard->before($packages);
            } else {
                foreach ($packages as $requested) {
                    if (!is_string($requested) || str_starts_with($requested, '-')) {
                        throw WorkspaceDiagnostic::error('bootstrap_constraints');
                    }
                    $package = explode(':', $requested, 2)[0];
                    if (!in_array($package, $allowed, true)) {
                        throw WorkspaceDiagnostic::error('bootstrap_non_native', ['%package%'=>$package]);
                    }
                }
            }
        }
        if (!is_file($backend.'/composer.lock')) {
            throw WorkspaceDiagnostic::error('initial_lock_required');
        }
        $databaseEnvironment = new WorkspaceDatabaseEnvironment();
        $setupState = (new SetupState())->read(dirname($backend));
        $configured = in_array($setupState, [SetupState::RUNNING, SetupState::DATABASE_READY, SetupState::COMPLETED], true);
        $target = $databaseEnvironment->checkpointTarget(
            $databaseEnvironment->resolve($backend),
            $configured,
            $bootstrap || $optionalBootstrap,
            $backend,
        );
        if ($target !== null) {
            WorkspaceSqlClientRouting::assertClientsAvailable($target->recoveryTarget()['driver']);
        }
        $databaseUrl = $target?->checkpointUrl();
        $databaseFiles = $target?->databaseFiles() ?? [];
        $databaseProcessEnv = $target?->childEnvironment() ?? [];
        $doctrineProbe = new WorkspaceDoctrineConnectionProbe();
        $expectedIdentity = $target === null ? null : $doctrineProbe->assertMatches($backend, $target, $configured, true);
        $verifyConnection = static function () use ($doctrineProbe, $backend, $target, $configured, $expectedIdentity): void {
            if ($target === null) {
                return;
            }
            $currentIdentity = $doctrineProbe->assertMatches($backend, $target, $configured, true);
            if ($expectedIdentity !== null) {
                WorkspaceSqlIdentity::assertMatches($expectedIdentity, $currentIdentity ?? []);
            }
        };
        $databaseBackup = new WorkspaceDatabaseBackup(strictDevelopmentRouting: true);
        $databaseCheckpoint = null;
        $databaseRecovery = null;
        $migrationJournal = dirname($backend).'/.symsvel/migration-recovery.json';
        $migrationJournalExisted = file_exists($migrationJournal) || is_link($migrationJournal);
        $detector = new SvelteBuildScopeDetector();
        $initialInventory = $interfaceUpdates === null ? [] : $detector->readInventory($backend);
        $initialComponents = $this->componentRoots($backend);
        $initialFiles = $this->workspaceFiles($backend, $databaseFiles);
        $transaction = $this->snapshots->begin($backend);
        $workspaceSnapshot = new WorkspaceFileSnapshot($backend, $transaction, databaseFiles: $databaseFiles);
        $receipts = new MigrationReceiptSnapshot(dirname($backend), $transaction);
        $vendorSnapshot = new RuntimeArtifactSnapshot($backend, $transaction.'/backend', ['vendor']);
        /** @var array<string, RuntimeArtifactSnapshot> $runtimeSnapshots */
        $runtimeSnapshots = [];
        try {
            if ($databaseUrl !== null) {
                $receipts->capture();
                $target?->assertSafeFiles();
                $databaseRecovery = new WorkspaceDatabaseRecoveryJournal($transaction, $lock->transactionId($backend), $target->recoveryTarget());
                $databaseCheckpoint = $databaseBackup->capture($backend, $databaseUrl, $expectedIdentity, $transaction);
                $databaseRecovery->captured($databaseCheckpoint);
            }
            $workspaceSnapshot->capture();
            $vendorSnapshot->capture();
            foreach (['bo', 'app', 'front'] as $component) {
                $directory = dirname($backend).'/'.$component;
                if (!is_dir($directory)) {
                    continue;
                }
                // Composer scripts need node_modules, while rollback must restore
                // any runtime mutation. Move originals into the checkpoint, then
                // recreate the active trees from that stable snapshot.
                $componentCheckpoint = $transaction.'/'.$component;
                if (!is_dir($componentCheckpoint) && !mkdir($componentCheckpoint, 0700, true)
                    && !is_dir($componentCheckpoint)) {
                    throw WorkspaceDiagnostic::error('runtime_checkpoint', ['%component%'=>$component]);
                }
                $runtime = new RuntimeArtifactSnapshot(
                    $directory,
                    $componentCheckpoint,
                    moveOnCapture: true,
                    keepWorkingCopy: true,
                );
                $runtime->capture();
                $runtimeSnapshots[$component] = $runtime;
            }
        } catch (\Throwable $failure) {
            // A capture that failed to move an original back must retain the
            // entire checkpoint. A successful local return is already handled
            // inside RuntimeArtifactSnapshot::capture().
            throw new WorkspaceRecoveryRequired(
                WorkspaceDiagnostic::message('snapshot_incomplete', ['%detail%'=>WorkspaceDiagnostic::detail($failure->getMessage()), '%checkpoint%'=>$transaction]),
                0,
                $failure,
            );
        }
        try {
            $backUpdate?->apply();
            if ($interfaceUpdates !== null) {
                (new WorkspaceNativeApply())->apply($backend, $interfaceUpdates);
            }
            $removedVersions = [];
            if ($arguments[0] === 'remove') {
                if ($target !== null) {
                    $verifyConnection();
                }
                $removedVersions = $this->removeModuleMigrations($backend, $arguments, $databaseUrl, $progress, $databaseProcessEnv);
            }
            // Adopt new mandatory modules only for a native Back update, under
            // the existing checkpoint. No child transaction and no early scripts.
            $nativeUpdate = $backUpdate === null ? null : NativeModuleUpdate::prepare($backend);
            $newNative = $nativeUpdate?->arguments() ?? [];
            if ($newNative !== []) {
                $require = ['require', ...$newNative];
                $this->prepareDevelopmentModuleRepositories($backend, $require, $progress, $databaseProcessEnv);
                $this->execute(['composer', ...$require, '--no-update', '--no-scripts', '--no-interaction'], $backend, $progress, $databaseProcessEnv);
            }
            $this->prepareDevelopmentModuleRepositories($backend, $arguments, $progress, $databaseProcessEnv);
            // Composer's post-update scripts run cache:clear before the application's
            // legacy module-sync hook. Defer them until ownership is refreshed.
            $deferScripts = is_file($backend.'/bin/console');
            $composerArguments = array_merge(['composer'], $arguments, $deferScripts ? ['--no-scripts'] : []);
            $this->execute($composerArguments, $backend, $progress, $databaseProcessEnv);
            // Verify resolved optional packages and native preservation before
            // any application post-update script or Symfony module sync.
            $optionalGuard?->after();
            $nativeUpdate?->assertInstalled();
            if ($deferScripts) {
                (new ComposerInterfaceHookPublisher())->publish($backend);
                // Pure PHP metadata writers: never boot Symfony with stale module paths.
                (new \SymSvel\Tooling\Module\ComposerModuleBundleMapWriter())->write($backend);
                (new \SymSvel\Tooling\Module\ComposerModuleInventoryWriter())->write($backend);
                if ($target !== null && $doctrineProbe->required($backend, $configured)) {
                    // The native precache path preserves the ACL anchor and
                    // invalidates compiled containers before inspecting new
                    // dependencies/configuration. Do not boot stale classes.
                    $this->execute([PhpCliExecutableResolver::resolve(), 'scripts/symsvel-module-precache.php', '--cache-only'],
                        $backend, $progress, $databaseProcessEnv);
                    $verifyConnection();
                }
                // Global updates own the final builds; the existing hook still
                // publishes module sources and routes before migrations.
                $this->execute(['composer', 'run-script', 'post-update-cmd'], $backend, $progress,
                    $databaseProcessEnv + ($interfaceUpdates === null ? [] : ['SYMSVEL_DEFER_BUILDS' => '1']));

            }
            if ($target !== null) {
                $verifyConnection();
            }
            // Ownership compilation consumes the refreshed Composer module inventory.
            // Publish it before booting the container for migrations or settings.
            if (is_file($backend.'/bin/console')) {
                $this->execute([PhpCliExecutableResolver::resolve(), 'bin/console', 'symsvel:module:sync', '--source=composer', '--no-interaction'], $backend, $progress, $databaseProcessEnv);
            }
            $this->applyComposerMigrations($backend, $databaseUrl, $progress, $bootstrap || $optionalBootstrap, $databaseProcessEnv);
            if ($databaseUrl !== null && is_file($backend.'/vendor/symsvel-framework/module-settings/back/src/SettingsBundle.php')) {
                $this->execute([PhpCliExecutableResolver::resolve(), 'bin/console', 'symsvel:settings:sync', '--no-interaction'], $backend, $progress, $databaseProcessEnv);
            }
            // The bundle owns its tables and import logic. Tooling only invokes
            // the post-migration operation while the Composer rollback is active.
            if ($databaseUrl !== null && is_file($backend.'/vendor/symsvel-framework/module-languages/back/src/LanguagesBundle.php')) {
                $this->execute([PhpCliExecutableResolver::resolve(), 'bin/console', 'symsvel:languages:translations:sync', '--no-interaction'], $backend, $progress, $databaseProcessEnv);
            }
            // No physical projection reconciliation inside the SQL rollback
            // window. Check the installed (new) module against its journal.
            if ($databaseUrl !== null && is_file($backend.'/vendor/symsvel-framework/module-contents/back/src/Publication/EditorialImageProjectionJournal.php')) {
                $this->execute([PhpCliExecutableResolver::resolve(), 'bin/console', 'symsvel:documents:projections:verify', '--no-interaction'], $backend, $progress, $databaseProcessEnv);
            }
            $this->removeCompiledMigrations($backend, $removedVersions);
            if ($interfaceUpdates !== null) {
                $changedScopes = $detector->changedScopes(dirname($backend), $initialInventory, $detector->readInventory($backend));
                $this->buildNativeInterfaces($backend, $interfaceUpdates, $changedScopes, $progress);
            }
            if ($backUpdate !== null || $interfaceUpdates !== null) {
                $this->execute(['composer', 'audit', '--locked'], $backend, $progress, $databaseProcessEnv);
                $backUpdate?->commit();
            }
            // The component owner must finish synchronization/build while the
            // Composer manifests, vendor and runtime checkpoints are still live.
            $completeComponent?->__invoke();
        } catch (\Throwable $failure) {
            $recoveryErrors = [];
            if ($databaseCheckpoint !== null) {
                try {
                    $target?->assertSafeFiles();
                    $databaseRecovery->beforeRestore($databaseCheckpoint);
                    $databaseBackup->restore($databaseUrl, $databaseCheckpoint);
                    // The receipt registry lives outside backend/, so a source
                    // rollback alone cannot restore its database correspondence.
                    $receipts->restore();
                    $databaseRecovery->databaseRestored();
                } catch (\Throwable $recovery) {
                    $recoveryErrors[] = WorkspaceDiagnostic::message('db_restore', ['%driver%'=>$databaseCheckpoint['driver'], '%detail%'=>WorkspaceDiagnostic::detail($recovery->getMessage())]);
                }
            }
            // Every recovery step is independent: a failed manifest restore
            // must not prevent vendor, sources or frontend artifacts recovery.
            try {
                $this->snapshots->restoreManifests($backend, $transaction);
            } catch (\Throwable $recovery) {
                $recoveryErrors[] = WorkspaceDiagnostic::message('manifests_restore', ['%detail%'=>WorkspaceDiagnostic::detail($recovery->getMessage())]);
            }
            try {
                $vendorSnapshot->restore();
            } catch (\Throwable $recovery) {
                $recoveryErrors[] = WorkspaceDiagnostic::message('vendor_restore', ['%detail%'=>WorkspaceDiagnostic::detail($recovery->getMessage())]);
            }
            try {
                $workspaceSnapshot->restore();
            } catch (\Throwable $recovery) {
                $recoveryErrors[] = WorkspaceDiagnostic::message('sources_restore', ['%detail%'=>WorkspaceDiagnostic::detail($recovery->getMessage())]);
            }
            foreach ($runtimeSnapshots as $component => $runtime) {
                try {
                    $runtime->restore();
                } catch (\Throwable $recovery) {
                    $recoveryErrors[] = WorkspaceDiagnostic::message('runtime_restore', ['%component%'=>strtoupper($component), '%detail%'=>WorkspaceDiagnostic::detail($recovery->getMessage())]);
                }
            }
            try {
                if (!is_file($backend.'/composer.lock')) {
                    throw new \RuntimeException(WorkspaceDiagnostic::message('initial_lock_missing'));
                }
                $restoredFiles = $this->workspaceFiles($backend, $databaseFiles);
                $changedFiles = array_keys(array_diff_assoc($restoredFiles, $initialFiles));
                $changedFiles = array_unique(array_merge($changedFiles, array_keys(array_diff_key($initialFiles, $restoredFiles))));
                if ($changedFiles !== []) {
                    throw new \RuntimeException(WorkspaceDiagnostic::message('files_changed', ['%files%'=>implode(', ', array_slice($changedFiles, 0, 10))]));
                }
                if ($this->componentRoots($backend) !== $initialComponents) {
                    // The native lifecycle owner may remove a component it
                    // created. An arbitrary Composer script has no such proof.
                    throw WorkspaceDiagnostic::error('component_roots_changed');
                }
            } catch (\Throwable $verification) {
                $recoveryErrors[] = WorkspaceDiagnostic::message('verification', ['%detail%'=>WorkspaceDiagnostic::detail($verification->getMessage())]);
            }
            $migrationJournalCleared = false;
            // A verified database checkpoint supersedes the migration executor's
            // interrupted-DDL warning. Only remove a journal created by this transaction.
            // Keep it if recovery failed, no DB checkpoint exists, or it predates us.
            if ($recoveryErrors === [] && $databaseCheckpoint !== null && !$migrationJournalExisted
                && (file_exists($migrationJournal) || is_link($migrationJournal))) {
                if (is_link($migrationJournal) || !is_file($migrationJournal) || !unlink($migrationJournal)) {
                    $recoveryErrors[] = WorkspaceDiagnostic::message('journal_clear_failed', ['%journal%'=>$migrationJournal]);
                } else {
                    $migrationJournalCleared = true;
                    if ($progress !== null) {
                        $progress(WorkspaceDiagnostic::message('journal_cleared').PHP_EOL);
                    }
                }
            }
            if ($recoveryErrors === [] && $databaseRecovery !== null) {
                try {
                    $databaseRecovery->workspaceRestored();
                } catch (\Throwable $evidenceFailure) {
                    $recoveryErrors[] = WorkspaceDiagnostic::detail($evidenceFailure->getMessage());
                }
            }
            if ($recoveryErrors !== []) {
                throw new WorkspaceRecoveryRequired(
                    WorkspaceDiagnostic::message('rollback_incomplete', ['%detail%'=>WorkspaceDiagnostic::detail($failure->getMessage()), '%errors%'=>implode(' ; ', $recoveryErrors), '%checkpoint%'=>$transaction]),
                    0,
                    $failure,
                );
            }
            // Database archive and journal are part of the same cleanup unit.
            // Recovery has been verified. Cleanup is separate housekeeping.
            try {
                $registry = new WorkspaceCleanupRegistry($backend);
                $registry->enqueue([$transaction]);
                $cleanup = $registry->cleanup();
                if ($cleanup['errors'] !== [] && $progress !== null) {
                    $progress(WorkspaceDiagnostic::message('rollback_cleanup_deferred', ['%detail%'=>WorkspaceDiagnostic::detail(implode(' ; ', $cleanup['errors']))]));
                }
            } catch (\Throwable $cleanupFailure) {
                if ($progress !== null) {
                    $progress(WorkspaceDiagnostic::message('rollback_cleanup_failed', ['%detail%'=>WorkspaceDiagnostic::detail($cleanupFailure->getMessage()), '%checkpoint%'=>$transaction]));
                }
            }
            // The existing journal contract works across old/new Tooling.
            // Never interpret translated child output as transaction state.
            throw WorkspaceDiagnostic::error('rollback_restored', [
                '%detail%'=>$migrationJournalCleared
                    ? WorkspaceDiagnostic::message('migration_failure_restored')
                    : WorkspaceDiagnostic::detail($failure->getMessage()),
            ], $failure);
        }
        if ($databaseRecovery !== null) {
            try {
                $databaseRecovery->committed();
            } catch (\Throwable $failure) {
                throw new WorkspaceRecoveryRequired(WorkspaceDiagnostic::detail($failure->getMessage()), 0, $failure);
            }
        }
        // Composer has succeeded. Register the checkpoint before deleting anything:
        // an interrupted cleanup can be retried without turning success into failure.
        try {
            $registry = new WorkspaceCleanupRegistry($backend);
            $registry->enqueue([$transaction]);
            $result = $registry->cleanup();
            if ($result['errors'] !== [] && $progress !== null) {
                $progress(WorkspaceDiagnostic::message('commit_cleanup_deferred', ['%detail%'=>WorkspaceDiagnostic::detail(implode(' ; ', $result['errors']))]));
            }
        } catch (\Throwable $cleanupFailure) {
            if ($progress !== null) {
                $progress(WorkspaceDiagnostic::message('commit_cleanup_failed', ['%detail%'=>WorkspaceDiagnostic::detail($cleanupFailure->getMessage()), '%checkpoint%'=>$transaction]));
            }
        }
        // Derived local docs are regenerated only after the Composer transaction
        // commits. Never publish module pages while a rollback is still possible.
        $this->docsRefresher->afterSuccess($backend, $progress);
    }

    /** Build the union of native, module and configuration changes exactly once. */
    private function buildNativeInterfaces(string $backend, array $prepared, array $changedScopes, ?callable $progress): void
    {
        foreach (['bo', 'app', 'front'] as $scope) {
            $directory = dirname($backend).'/'.$scope;
            if (!is_dir($directory)) {
                continue;
            }
            if (is_link($directory) || !is_file($directory.'/package.json')) {
                throw WorkspaceDiagnostic::error('native_interface_invalid', ['%component%'=>$scope]);
            }
            $entry = $prepared[$scope] ?? null;
            $nativeChanged = $entry !== null && $entry['incoming'] !== $entry['baseline'];
            $dependenciesChanged = $entry !== null && (
                ($entry['incoming']['package.json'] ?? null) !== ($entry['baseline']['package.json'] ?? null)
                || ($entry['incoming']['package-lock.json'] ?? null) !== ($entry['baseline']['package-lock.json'] ?? null)
            );
            $configuration = (new InterfaceApiOrigin())->publish($backend, $scope);
            $missingDependencies = !is_dir($directory.'/node_modules');
            if (!$nativeChanged && !in_array($scope, $changedScopes, true)
                && !$configuration['changed'] && !$missingDependencies && is_dir($directory.'/build')) {
                continue;
            }
            if ($dependenciesChanged || $missingDependencies) {
                $this->execute(['npm', 'ci'], $directory, $progress, $configuration['environment']);
            }
            $this->execute(['npm', 'run', 'build'], $directory, $progress, $configuration['environment']);
        }
    }

    /**
     * Register official module sources inside the transaction, after its
     * composer.json checkpoint. Never mutate third-party repositories.
     *
     * @param list<string> $arguments
     * @param null|callable(string):void $progress
     */
    private function prepareDevelopmentModuleRepositories(string $backend, array $arguments, ?callable $progress, array $databaseProcessEnv = []): void
    {
        if ($arguments[0] !== 'require') {
            return;
        }
        $modules = array_values(array_filter(
            array_slice($arguments, 1),
            static fn (string $argument): bool => (bool) preg_match('~^symsvel-framework/module-[a-z][a-z0-9-]*(?::[^\\s]+)?$~D', $argument),
        ));
        if ($modules === [] || ProjectChannel::read($backend) !== ProjectChannel::DEV) {
            return;
        }
        $manifest = json_decode((string) file_get_contents($backend.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($manifest)) {
            throw WorkspaceDiagnostic::error('composer_manifest_invalid');
        }
        $repositories = $manifest['repositories'] ?? [];
        if (!is_array($repositories)) {
            throw WorkspaceDiagnostic::error('composer_repositories_invalid');
        }
        foreach (array_slice($arguments, 1) as $argument) {
            if (!preg_match('~^(symsvel-framework/module-([a-z][a-z0-9-]*))(?:[:][^\\s]+)?$~D', $argument, $matches)) {
                continue;
            }
            $name = $matches[2];
            $key = 'module-'.$name.'-dev';
            $url = 'https://github.com/Symsvel-Framework/symsvel-module-'.$name.'.git';
            $local = dirname($backend).'/modules/'.$name;
            $repository = ['type' => 'vcs', 'url' => $url];
            if (is_dir($local) && !is_link($local)) {
                // A local development module takes precedence over remote VCS/Satis.
                // Composer path packages without a Git tag need an explicit dev-main version.
                $manifest = $local.'/composer.json';
                if (!is_file($manifest) || is_link($manifest)) {
                    throw WorkspaceDiagnostic::error('module_manifest_missing', ['%path%'=>$manifest]);
                }
                $package = json_decode((string) file_get_contents($manifest), true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($package) || ($package['name'] ?? null) !== $matches[1]) {
                    throw WorkspaceDiagnostic::error('module_name_incompatible', ['%path%'=>$local]);
                }
                $repository = [
                    'type' => 'path',
                    'url' => '../modules/'.$name,
                    'options' => [
                        'symlink' => true,
                        'versions' => [$matches[1] => 'dev-main'],
                    ],
                ];
            }
            if (array_key_exists($key, $repositories)) {
                if ($repositories[$key] !== $repository) {
                    throw WorkspaceDiagnostic::error('repository_incompatible', ['%repository%'=>$key]);
                }
                continue;
            }
            if ($repository['type'] === 'path') {
                $this->execute(['composer', 'config', '--json', 'repositories.'.$key, json_encode($repository, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)], $backend, $progress, $databaseProcessEnv);
            } else {
                $this->execute(['composer', 'config', 'repositories.'.$key, 'vcs', $url], $backend, $progress, $databaseProcessEnv);
            }
            $repositories[$key] = $repository;
        }
    }

    /**
     * Keep mandatory native modules installed. Use the same persisted manifest
     * already consumed by bootstrap, not a hardcoded Tooling package list.
     *
     * @param list<string> $arguments
     */
    private function preventNativeModuleRemoval(string $backend, array $arguments): void
    {
        $manifest = $backend.'/config/symsvel-native-modules.json';
        if (!file_exists($manifest) && !is_link($manifest)) {
            return; // Compatibility with isolated composer test fixtures.
        }
        if (is_link($manifest) || !is_file($manifest) || !is_readable($manifest)) {
            throw WorkspaceDiagnostic::error('native_manifest_untrusted');
        }
        $config = json_decode((string) file_get_contents($manifest), true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($config) || ($config['schema'] ?? null) !== 1
            || !is_array($config['modules'] ?? null) || !array_is_list($config['modules'])) {
            throw WorkspaceDiagnostic::error('native_manifest_invalid');
        }
        $required = $config['modules'];
        $components = $config['components'] ?? [];
        if (!is_array($components)) {
            throw WorkspaceDiagnostic::error('native_components_invalid');
        }
        foreach ($components as $component => $packages) {
            if (!in_array($component, ['bo', 'app', 'front'], true)
                || !is_array($packages) || !array_is_list($packages)) {
                throw WorkspaceDiagnostic::error('native_components_invalid');
            }
            if (is_dir(dirname($backend).'/'.$component)) {
                array_push($required, ...$packages);
            }
        }
        foreach ($arguments as $argument) {
            if (!is_string($argument) || !str_starts_with($argument, 'symsvel-framework/module-')) {
                continue;
            }
            if (in_array($argument, $required, true)) {
                throw WorkspaceDiagnostic::domain('native_removal_refused', ['%package%'=>$argument]);
            }
        }
    }

    /** @param list<string> $arguments
     *  @param null|callable(string):void $progress
     *  @return list<string> Doctrine versions removed by this transaction
     */
    private function removeModuleMigrations(string $backend, array $arguments, ?string $databaseUrl, ?callable $progress, array $databaseProcessEnv = []): array
    {
        $packages = array_values(array_filter(
            array_slice($arguments, 1),
            static fn (string $arg): bool => !str_starts_with($arg, '-'),
        ));
        if ($packages === []) {
            return [];
        }
        $registry = new ModuleMigrationRegistry();
        $workspace = dirname($backend);
        $registered = $registry->read($workspace);
        $removing = [];
        foreach ($packages as $package) {
            if (!preg_match('~^symsvel-framework/module-([a-z][a-z0-9-]*)$~D', $package, $matches)) {
                continue;
            }
            foreach ($registered as $key => $receipt) {
                if (str_starts_with($key, $matches[1].'/')) {
                    $removing[$key] = $receipt;
                }
            }
        }
        if ($removing === []) {
            return [];
        }
        if ($databaseUrl === null) {
            throw WorkspaceDiagnostic::error('removal_checkpoint_required');
        }
        $versions = [];
        foreach ($removing as $receipt) {
            $versions[$receipt['doctrine']] = true;
        }
        foreach ($registered as $key => $receipt) {
            if (!isset($removing[$key]) && isset($versions[$receipt['doctrine']])) {
                throw WorkspaceDiagnostic::domain('shared_migration');
            }
        }
        $executor = new ModuleMigrationExecutor();
        $orderedVersions = array_keys($versions);
        rsort($orderedVersions, SORT_STRING);
        foreach ($orderedVersions as $version) {
            if ($progress !== null) {
                $progress(WorkspaceDiagnostic::message('down', ['%version%'=>$version]).PHP_EOL);
            }
            $executor->execute($backend, $version, 'down', $databaseProcessEnv);
        }
        $registry->write($workspace, $registry->withoutSources($workspace, array_keys($removing)));
        return $orderedVersions;
    }

    /** @param list<string> $versions */
    private function removeCompiledMigrations(string $backend, array $versions): void
    {
        foreach ($versions as $version) {
            if (!preg_match('/^DoctrineMigrations\\\\(Version[A-Za-z0-9_]+)$/D', $version, $matches)) {
                throw WorkspaceDiagnostic::error('doctrine_version_invalid', ['%version%'=>$version]);
            }
            $path = $backend.'/migrations/'.$matches[1].'.php';
            if (is_link($path)) {
                throw WorkspaceDiagnostic::error('migration_symlink', ['%path%'=>$path]);
            }
            if (!is_file($path) || !unlink($path)) {
                throw WorkspaceDiagnostic::error('migration_cleanup', ['%path%'=>$path]);
            }
        }
    }

    /** @param null|callable(string):void $progress */
    private function applyComposerMigrations(string $backend, ?string $databaseUrl, ?callable $progress, bool $bootstrap, array $databaseProcessEnv = []): void
    {
        $workspace = dirname($backend);
        $registry = new ModuleMigrationRegistry();
        $registered = $registry->read($workspace);
        $sources = (new ComposerModuleMigrationCatalog())->discover($backend);
        $changes = (new ModuleMigrationDiff())->compare($sources, $registered);
        if ($changes['removed'] !== []) {
            throw WorkspaceDiagnostic::domain('migration_sources_missing', ['%sources%'=>implode(', ', $changes['removed'])]);
        }
        if ($changes['pending'] === []) {
            return;
        }
        if ($databaseUrl === null) {
            if ($bootstrap && $this->isUnconfiguredWorkspace($backend)) {
                if ($progress !== null) {
                    $progress(WorkspaceDiagnostic::message('bootstrap_pending').PHP_EOL);
                }
                return;
            }
            throw WorkspaceDatabaseEnvironment::error('checkpoint_mismatch');
        }
        if ($progress !== null) {
            $progress(WorkspaceDiagnostic::message('compile_migrations').PHP_EOL);
        }
        $this->execute([
            PhpCliExecutableResolver::resolve(), 'bin/console', 'symsvel:module:migrations:compile',
            '--source=composer', '--execute', '--no-interaction',
        ], $backend, $progress, $databaseProcessEnv);
    }

    /** An explicit bootstrap request is valid only before any module migration receipt exists. */
    private function isUnconfiguredWorkspace(string $backend): bool
    {
        $registry = new ModuleMigrationRegistry();
        return (new SetupState())->read(dirname($backend)) === SetupState::PENDING
            && $registry->read(dirname($backend)) === []
            && !is_file($backend.'/.env.local')
            && !is_link($backend.'/.env.local');
    }

    /** @return array<string,string> Presence of roots, even if they contain no source files. */
    private function componentRoots(string $backend): array
    {
        $roots = [];
        foreach (['bo', 'app', 'front'] as $component) {
            $path = dirname($backend).'/'.$component;
            clearstatcache(true, $path);
            $roots[$component] = is_link($path) ? 'link' : (is_dir($path) ? 'directory' : (file_exists($path) ? 'file' : 'absent'));
        }
        return $roots;
    }

    /**
     * Fingerprint application source in all workspace components. This detects
     * unrolled-back changes without falsely claiming they have been restored.
     *
     * @return array<string, string>
     */
    private function workspaceFiles(string $backend, array $databaseFiles = []): array
    {
        $files = [];
        foreach (['backend' => $backend, 'bo' => dirname($backend).'/bo', 'app' => dirname($backend).'/app', 'front' => dirname($backend).'/front'] as $component => $directory) {
            if (!is_dir($directory)) {
                continue;
            }
            foreach ($this->projectFiles($directory, $component === 'backend', $databaseFiles) as $path => $fingerprint) {
                $files[$component.'/'.$path] = $fingerprint;
            }
        }

        return $files;
    }

    /** @return array<string, string> */
    private function projectFiles(string $backend, bool $isBackend, array $databaseFiles = []): array
    {
        $files = [];
        // Prune dependency and transaction directories before traversal, not after.
        // A post-filter still walks every file in vendor/, which can be enormous.
        $directory = new \RecursiveDirectoryIterator($backend, \FilesystemIterator::SKIP_DOTS);
        $filtered = new \RecursiveCallbackFilterIterator(
            $directory,
            static function (\SplFileInfo $entry) use ($backend, $isBackend, $databaseFiles): bool {
                $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($entry->getPathname(), strlen($backend) + 1));
                if (in_array(str_replace(DIRECTORY_SEPARATOR, '/', $entry->getPathname()), $databaseFiles, true)) {
                    return false;
                }
                if ($isBackend && WorkspaceFileSnapshot::isBackendRuntimePath($relative)) {
                    return false;
                }
                if ($entry->isDir() && !$entry->isLink()) {
                    return !in_array($entry->getFilename(), ['node_modules', '.git', '.svelte-kit', '.next', 'build', 'dist', '.cache'], true)
                    && !($entry->getFilename() === 'vendor' && str_replace(DIRECTORY_SEPARATOR, '/', $entry->getPath()) === str_replace(DIRECTORY_SEPARATOR, '/', $backend))
                        && !($entry->getFilename() === 'transactions' && basename(dirname($entry->getPathname())) === '.symsvel');
                }

                return true;
            },
        );
        $iterator = new \RecursiveIteratorIterator($filtered, \RecursiveIteratorIterator::LEAVES_ONLY);
        foreach ($iterator as $file) {
            if (LocalMetadata::isIgnored($file) || (!$file->isFile() && !$file->isLink())) {
                continue;
            }
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($backend) + 1));
            if (preg_match('~^(?:vendor|node_modules|\\.git|\\.symsvel/transactions)/~', $relative)
                || in_array($relative, ['composer.json', 'composer.lock', 'symfony.lock', '.symsvel/cleanup-pending.json'], true)) {
                continue;
            }
            $files[$relative] = $file->isLink()
                ? 'symlink:'.readlink($file->getPathname())
                : 'file:'.hash_file('sha256', $file->getPathname()).':mode:'.decoct(fileperms($file->getPathname()) & 0777);
        }
        return $files;
    }

    /** @param list<string> $command */
    private function execute(array $command, string $backend, ?callable $progress, array $environment = []): void
    {
        if ($this->commandRunner !== null) {
            ($this->commandRunner)($command, $backend, $progress, $environment);
            return;
        }
        try {
            $process = new Process(NativeCommand::resolve($command), $backend, $environment);
            $process->setTimeout(900);
            if ($progress === null) {
                $process->disableOutput();
            }
            $process->run($progress === null ? null : static function (string $type, string $output) use ($progress): void {
                $progress($output);
            });
        } catch (ProcessException $failure) {
            throw WorkspaceDiagnostic::processFailure($command, null, previous: $failure);
        }
        if (!$process->isSuccessful()) {
            throw WorkspaceDiagnostic::processFailure($command, $process->getExitCode());
        }
    }
}
