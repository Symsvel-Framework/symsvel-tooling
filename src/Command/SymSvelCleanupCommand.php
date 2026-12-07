<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Command;

use SymSvel\Tooling\Update\WorkspaceDiagnostic;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use SymSvel\Tooling\Update\WorkspaceCleanupRegistry;

#[AsCommand(name: 'symsvel:cleanup')]
final class SymSvelCleanupCommand extends Command
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setDescription(WorkspaceDiagnostic::message('cleanup_description'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        try {
            $result = (new WorkspaceCleanupRegistry($this->projectDir))->cleanup();
            if ($result['errors'] !== []) {
                $io->warning(WorkspaceDiagnostic::message('cleanup_partial', ['%detail%'=>WorkspaceDiagnostic::detail(implode(' ; ', $result['errors']))]));
                return Command::FAILURE;
            }
            $io->success(WorkspaceDiagnostic::message('cleanup_complete', ['%removed%'=>(string) $result['removed'], '%remaining%'=>(string) $result['remaining']]));
            return Command::SUCCESS;
        } catch (\Throwable $failure) {
            $io->error(\Symfony\Component\Console\Formatter\OutputFormatter::escape(WorkspaceDiagnostic::format($failure)));
            return Command::FAILURE;
        }
    }
}
