<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Command;

use SymSvel\Tooling\Update\WorkspaceDiagnostic;

use SymSvel\Tooling\Update\BackendNativeUpdater;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsCommand(name: 'symsvel:update')]
final class SymSvelUpdateCommand extends Command
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
        #[Autowire('%kernel.environment%')] private readonly string $environment,
        private readonly TranslatorInterface $translator,
        #[Autowire('%kernel.default_locale%')] private readonly string $locale = 'en',
        private readonly BackendNativeUpdater $updater = new BackendNativeUpdater(),
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setDescription($this->message('description'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!in_array($this->environment, ['dev', 'test'], true)) {
            $io->error($this->message('environment_refused'));
            return Command::FAILURE;
        }
        $started = microtime(true);
        $io->title($this->message('title'));
        try {
            // The console and standalone CLI share the same native preparation
            // and Composer transaction; never invoke the historical updater.
            $this->updater->updateWorkspace($this->projectDir, static function (string $message) use ($output): void {
                $output->write($message, false, OutputInterface::OUTPUT_RAW);
            });
        } catch (\Throwable $exception) {
            $io->error($this->message('failure'));
            // Existing technical diagnostics and subprocess logs are preserved.
            $output->writeln(OutputFormatter::escape(WorkspaceDiagnostic::format($exception)));
            return Command::FAILURE;
        }
        $io->success($this->message('success', ['%seconds%' => sprintf('%.1f', microtime(true) - $started)]));
        return Command::SUCCESS;
    }

    private function message(string $name, array $parameters = []): string
    {
        $locale = strtolower(str_replace('-', '_', $this->locale));
        $locale = $locale === 'fr' || str_starts_with($locale, 'fr_') ? 'fr' : 'en';
        return $this->translator->trans('update.'.$name, $parameters, 'tooling_update', $locale);
    }
}
