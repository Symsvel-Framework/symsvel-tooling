<?php

declare(strict_types=1);

namespace SymSvel\Tooling;

use SymSvel\Module\Documents\DocumentsBundle;
use SymSvel\Module\Contents\Publication\ContentExposure;
use SymSvel\Module\Contents\Publication\EditorialImageProjectionJournal;
use SymSvel\Tooling\Command\SymSvelProjectionVerifyCommand;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ContainerInterface;
use SymSvel\Tooling\Command\SymSvelDocumentRecoveryCommand;
use SymSvel\Tooling\Command\SymSvelDocumentRecoveryStatusCommand;
use SymSvel\Tooling\Command\SymSvelInstallCommand;
use SymSvel\Tooling\Command\SymSvelSetupFinalizeCommand;
use SymSvel\Tooling\Command\SymSvelSetupDatabaseCommand;
use SymSvel\Tooling\Command\SymSvelProductionMigrateCommand;
use SymSvel\Tooling\Command\SymSvelProductionVerifyCommand;
use SymSvel\Tooling\Command\SymSvelSetupCompleteCommand;
use SymSvel\Tooling\Command\SymSvelMakeModuleCommand;
use SymSvel\Tooling\Command\SymSvelDocumentationSyncCommand;
use SymSvel\Tooling\Command\SymSvelDevDocumentationBuildCommand;
use SymSvel\Tooling\Documentation\ComposerDocumentationAssembler;
use SymSvel\Tooling\Module\ModuleMaker;
use SymSvel\Tooling\Module\ModuleManifest;
use SymSvel\Tooling\Module\ModuleRegistry;
use SymSvel\Tooling\Module\ModulePlanner;
use SymSvel\Tooling\Module\ModuleRemovalPlanner;
use SymSvel\Tooling\Module\ModuleMigrationCatalog;
use SymSvel\Tooling\Module\ModuleMigrationCompiler;
use SymSvel\Tooling\Module\ModuleMigrationExecutor;
use SymSvel\Tooling\Module\ModuleMigrationRecovery;
use SymSvel\Tooling\Module\ModuleMigrationRemovalPlan;
use SymSvel\Tooling\Module\ModuleTableBackup;
use SymSvel\Tooling\Module\ModuleTableOwnership;
use SymSvel\Tooling\Module\ModuleRemovalTransaction;
use SymSvel\Tooling\Command\SymSvelModuleRemovalMigrationsPlanCommand;
use SymSvel\Tooling\Command\SymSvelModuleRemovalMigrationsExecuteCommand;
use SymSvel\Tooling\Command\SymSvelModuleRemovalRecoveryStatusCommand;
use SymSvel\Tooling\Module\ModuleMigrationDiff;
use SymSvel\Tooling\Module\ModuleMigrationRegistry;
use SymSvel\Tooling\Module\ModuleSynchronizer;
use SymSvel\Tooling\Command\SymSvelModulePlanCommand;
use SymSvel\Tooling\Command\SymSvelModuleSyncCommand;
use SymSvel\Tooling\Command\SymSvelModuleRemovalPlanCommand;
use SymSvel\Tooling\Command\SymSvelModuleMigrationsCompileCommand;
use SymSvel\Tooling\Command\SymSvelModuleMigrateCommand;
use SymSvel\Tooling\Command\SymSvelModuleMigrationRecoveryStatusCommand;
use SymSvel\Tooling\Command\SymSvelModuleMigrationRecoverCommand;
use SymSvel\Tooling\Command\SymSvelModuleMigrationsRecoveryFinalizeCommand;
use SymSvel\Tooling\Module\ModuleInventoryWriter;
use SymSvel\Tooling\Module\ModuleBundleResolver;
use SymSvel\Tooling\Module\ModuleBundleMapWriter;
use SymSvel\Tooling\Command\SymSvelUpdateCommand;
use SymSvel\Tooling\Command\SymSvelComponentUpdateCommand;
use SymSvel\Tooling\Command\SymSvelCleanupCommand;
use SymSvel\Tooling\Installation\ComponentInstaller;
use SymSvel\Tooling\Installation\DevDocumentationBuilder;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

final class SymSvelToolingBundle extends AbstractBundle
{
    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $container->extension('framework', ['translator' => ['paths' => [dirname(__DIR__).'/translations']]]);
    }

    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        // Keep recovery optional; projects without Documents do not need its
        // services, storage environment variable or translation catalogues.
        if (class_exists(DocumentsBundle::class)) {
            if (!$builder->hasParameter('env(STORAGE_ROOT)')) {
                $builder->setParameter('env(STORAGE_ROOT)', '');
            }
            $container->services()
                ->set(SymSvelDocumentRecoveryCommand::class)
                ->autowire()
                ->autoconfigure()
                ->set(SymSvelDocumentRecoveryStatusCommand::class)
                ->autowire()
                ->autoconfigure();
            foreach ([SymSvelDocumentRecoveryCommand::class,SymSvelDocumentRecoveryStatusCommand::class] as $command) {
                $builder->getDefinition($command)->setArgument('$projectionExposure',
                    new Reference(ContentExposure::class,ContainerInterface::NULL_ON_INVALID_REFERENCE));
            }
        }
        // Old/absent Contents versions must not acquire a new requirement.
        // The maintenance command exists only with the native metadata gate.
        if (class_exists(EditorialImageProjectionJournal::class)
            && method_exists(EditorialImageProjectionJournal::class,'assertMaintenanceConsistent')) {
            $container->services()->set(SymSvelProjectionVerifyCommand::class)->autowire()->autoconfigure();
        }
        $container->services()
            ->set(ComposerDocumentationAssembler::class)
            ->autowire()
            ->autoconfigure()
            ->set(SymSvelDocumentationSyncCommand::class)
            ->autowire()
            ->autoconfigure()
            ->set(SymSvelDevDocumentationBuildCommand::class)
            ->autowire()
            ->autoconfigure()
            ->set(ModuleManifest::class)
            ->autowire()
            ->autoconfigure()
            ->set(ModuleRegistry::class)
            ->autowire()
            ->autoconfigure()
            ->set(ModulePlanner::class)
            ->autowire()
            ->autoconfigure()
            ->set(ModuleRemovalTransaction::class)
            ->autowire()
            ->autoconfigure()
            ->set(ModuleTableOwnership::class)
            ->autowire()
            ->autoconfigure()
            ->set(ModuleTableBackup::class)
            ->autowire()
            ->autoconfigure()
            ->set(ModuleMigrationRemovalPlan::class)
            ->autowire()
            ->autoconfigure()
            ->set(SymSvelModuleRemovalRecoveryStatusCommand::class)
            ->autowire()
            ->autoconfigure()
            ->set(SymSvelModuleRemovalMigrationsExecuteCommand::class)
            ->autowire()
            ->autoconfigure()
            ->set(SymSvelModuleRemovalMigrationsPlanCommand::class)
            ->autowire()
            ->autoconfigure()
            ->set(ModuleMigrationRecovery::class)
            ->autowire()
            ->autoconfigure()
            ->set(ModuleMigrationExecutor::class)
            ->autowire()
            ->autoconfigure()
            ->set(ModuleMigrationCompiler::class)
            ->autowire()
            ->autoconfigure()
            ->set(ModuleMigrationCatalog::class)
            ->autowire()
            ->autoconfigure()
            ->set(ModuleMigrationDiff::class)
            ->autowire()
            ->autoconfigure()
            ->set(ModuleMigrationRegistry::class)
            ->autowire()
            ->autoconfigure()
            ->set(ModuleRemovalPlanner::class)
            ->autowire()
            ->autoconfigure()
            ->set(ModuleSynchronizer::class)
            ->autowire()
            ->autoconfigure()
            ->set(SymSvelModulePlanCommand::class)
            ->autowire()
            ->autoconfigure()
            ->set(ModuleBundleResolver::class)
            ->autowire()
            ->autoconfigure()
            ->set(ModuleBundleMapWriter::class)
            ->autowire()
            ->autoconfigure()
            ->set(ModuleInventoryWriter::class)
            ->autowire()
            ->autoconfigure()
            ->set(SymSvelModuleMigrationsRecoveryFinalizeCommand::class)
            ->autowire()
            ->autoconfigure()
            ->set(SymSvelModuleMigrationRecoverCommand::class)
            ->autowire()
            ->autoconfigure()
            ->set(SymSvelModuleMigrationRecoveryStatusCommand::class)
            ->autowire()
            ->autoconfigure()
            ->set(SymSvelModuleMigrateCommand::class)
            ->autowire()
            ->autoconfigure()
            ->set(SymSvelModuleMigrationsCompileCommand::class)
            ->autowire()
            ->autoconfigure()
            ->set(SymSvelModuleRemovalPlanCommand::class)
            ->autowire()
            ->autoconfigure()
            ->set(SymSvelModuleSyncCommand::class)
            ->autowire()
            ->autoconfigure()
            ->set(ModuleMaker::class)
            ->autowire()
            ->autoconfigure()
            ->set(SymSvelMakeModuleCommand::class)
            ->autowire()
            ->autoconfigure()
            ->set(ComponentInstaller::class)
            ->autowire()
            ->autoconfigure()
            ->set(DevDocumentationBuilder::class)
            ->autowire()
            ->autoconfigure()
            ->set(SymSvelInstallCommand::class)
            ->autowire()
            ->autoconfigure()
            ->set(SymSvelProductionMigrateCommand::class)
            ->autowire()
            ->autoconfigure()
            ->set(SymSvelProductionVerifyCommand::class)
            ->autowire()
            ->autoconfigure()
            ->set(SymSvelSetupDatabaseCommand::class)
            ->autowire()
            ->autoconfigure()
            ->set(SymSvelSetupCompleteCommand::class)
            ->autowire()
            ->autoconfigure()
            ->set(SymSvelSetupFinalizeCommand::class)
            ->autowire()
            ->autoconfigure()
            ->set(SymSvelUpdateCommand::class)
            ->autowire()
            ->autoconfigure()
            ->set(SymSvelCleanupCommand::class)
            ->autowire()
            ->autoconfigure()
            ->set(SymSvelComponentUpdateCommand::class)
            ->autowire()
            ->autoconfigure();
        $builder->getDefinition(SymSvelProductionVerifyCommand::class)
            ->setArgument('$projectionJournal',new Reference(EditorialImageProjectionJournal::class,ContainerInterface::NULL_ON_INVALID_REFERENCE));
    }
}
