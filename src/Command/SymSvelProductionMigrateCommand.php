<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Command;

use Doctrine\DBAL\Connection;
use SymSvel\Tooling\Module\ComposerModuleMigrationCatalog;
use SymSvel\Tooling\Module\ProductionMigrationDelivery;
use SymSvel\Tooling\Process\PhpCliExecutableResolver;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Process;

#[AsCommand(name: 'symsvel:production:migrate', description: 'Deliver versioned production migrations and synchronize their receipts')]
final class SymSvelProductionMigrateCommand extends Command
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')] private readonly string $backend,
        #[Autowire('%kernel.environment%')] private readonly string $environment,
        #[Autowire('%env(resolve:DATABASE_URL)%')] private readonly string $databaseUrl,
        private readonly Connection $connection,
        private readonly ComposerModuleMigrationCatalog $catalog = new ComposerModuleMigrationCatalog(),
        private readonly ProductionMigrationDelivery $delivery = new ProductionMigrationDelivery(),
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('maintenance-confirmed', null, InputOption::VALUE_NONE, 'Confirm application writes have been stopped and production backup is authorized');
        $this->addOption('verified-db', null, InputOption::VALUE_NONE, 'Confirm manual SQL inspection after an interrupted migration');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            if ($this->environment !== 'prod' || PHP_SAPI !== 'cli' || !$input->getOption('maintenance-confirmed')) {
                throw new \DomainException('Production CLI delivery requires prod and --maintenance-confirmed.');
            }
            $php = PhpCliExecutableResolver::resolve();
            $run = function (string $command, array $options = []) use ($php, $output): void {
                $output->writeln('Running '.$command.'...');
                $process = new Process([$php, 'bin/console', $command, ...$options, '--env=prod', '--no-interaction'], $this->backend, ['APP_ENV' => 'prod', 'APP_DEBUG' => '0']);
                $process->setTimeout(null);
                $process->run();
                if (!$process->isSuccessful()) {
                    // Child exceptions can contain SQL or connection details.
                    throw new \RuntimeException($command.' failed (exit '.$process->getExitCode().'). Inspect private server logs.');
                }
            };
            $backup = $this->delivery->deliver(
                $this->backend,
                $this->connection,
                $this->databaseUrl,
                $this->catalog->discover($this->backend),
                static fn () => $run('doctrine:migrations:migrate', ['--allow-no-migration']),
                function () use ($run): void {
                    if (is_file($this->backend.'/vendor/symsvel-framework/module-settings/back/src/SettingsBundle.php')) {
                        $run('symsvel:settings:sync');
                    }
                    if (is_file($this->backend.'/vendor/symsvel-framework/module-languages/back/src/LanguagesBundle.php')) {
                        $run('symsvel:languages:translations:sync');
                    }
                },
                (bool) $input->getOption('verified-db'),
            );
            $output->writeln('<info>Production migrations and metadata synchronized. Database checkpoint retained: '.basename($backup).'</info>');
            return Command::SUCCESS;
        } catch (\Throwable $failure) {
            // Technical exceptions from the database or backup client can include secrets.
            $output->writeln('<error>Production delivery refused or interrupted. Inspect the private server journal and logs before retrying.</error>');
            if ($failure instanceof \DomainException) {
                $output->writeln($failure->getMessage());
            }
            return Command::FAILURE;
        }
    }
}
