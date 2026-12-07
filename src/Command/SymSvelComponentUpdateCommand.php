<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Command;

use SymSvel\Tooling\Update\WorkspaceDiagnostic;

use SymSvel\Tooling\Update\ComponentUpdater;
use SymSvel\Tooling\Installation\ComponentLifecycleInstaller;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Entry point for the CLI's component lifecycle.
 *
 * Existing components are updated through a native-file manifest and source/runtime checkpoints.
 */
#[AsCommand(name: 'symsvel:component:update')]
final class SymSvelComponentUpdateCommand extends Command
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
        private readonly ComponentUpdater $updater = new ComponentUpdater(),
        private readonly ComponentLifecycleInstaller $lifecycleInstaller = new ComponentLifecycleInstaller(),
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setDescription(WorkspaceDiagnostic::message('component_description'));
        $this->addArgument('component', InputArgument::REQUIRED, WorkspaceDiagnostic::message('component_argument'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $component = $input->getArgument('component');
        if (!is_string($component) || !in_array($component, ['bo', 'app', 'front'], true)) {
            $io->error(WorkspaceDiagnostic::format(WorkspaceDiagnostic::argument('component_invalid')));
            return Command::INVALID;
        }

        if (basename(rtrim($this->projectDir, '/')) !== 'backend'
            || !is_file($this->projectDir.'/composer.json')) {
            $io->error(WorkspaceDiagnostic::format(WorkspaceDiagnostic::error('backend_required')));
            return Command::FAILURE;
        }

        $workspace = dirname($this->projectDir);
        $target = $workspace.'/'.$component;
        if (file_exists($target) || is_link($target)) {
            try {
                $this->updater->update($this->projectDir, $component, static function (string $message) use ($output): void {
                    $output->write($message, false, OutputInterface::OUTPUT_RAW);
                });
                $io->success(WorkspaceDiagnostic::message('component_updated', ['%component%'=>$component]));
                return Command::SUCCESS;
            } catch (\Throwable $exception) {
                $io->error(\Symfony\Component\Console\Formatter\OutputFormatter::escape(WorkspaceDiagnostic::format($exception)));
                return Command::FAILURE;
            }
        }

        try {
            $this->lifecycleInstaller->install($this->projectDir, $component);
        } catch (\Throwable $exception) {
            $io->error(\Symfony\Component\Console\Formatter\OutputFormatter::escape(WorkspaceDiagnostic::format($exception)));
            return Command::FAILURE;
        }

        $io->success(WorkspaceDiagnostic::message('component_installed', ['%component%'=>$component]));
        return Command::SUCCESS;
    }
}
