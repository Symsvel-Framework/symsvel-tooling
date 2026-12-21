<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Command;

use Doctrine\DBAL\Connection;
use SymSvel\Module\Contents\Publication\ContentExposure;
use SymSvel\Tooling\Installation\DocumentRecoveryRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsCommand(name: 'symsvel:documents:recover')]
final class SymSvelDocumentRecoveryCommand extends Command
{
    private readonly DocumentRecoveryMessages $messages;

    public function __construct(
        #[Autowire('%kernel.project_dir%')] private readonly string $backend,
        #[Autowire('%env(STORAGE_ROOT)%')] private readonly string $storageRoot,
        private readonly Connection $connection,
        TranslatorInterface $translator,
        #[Autowire('%kernel.default_locale%')] private readonly string $locale = 'en',
        private readonly DocumentRecoveryRunner $runner = new DocumentRecoveryRunner(),
        private readonly ?ContentExposure $projectionExposure = null,
    ) {
        $this->messages = new DocumentRecoveryMessages($translator);
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setDescription($this->messages->message('description', $this->locale))
            ->addArgument('action', InputArgument::REQUIRED, $this->messages->message('action', $this->locale))
            ->addArgument('id', InputArgument::REQUIRED, $this->messages->message('id', $this->locale))
            ->addOption('writers-stopped', null, InputOption::VALUE_NONE, $this->messages->message('writers_stopped', $this->locale))
            ->addOption('volume-confirmed', null, InputOption::VALUE_NONE, $this->messages->message('volume_confirmed', $this->locale))
            ->addOption('http-gate-confirmed', null, InputOption::VALUE_NONE, $this->messages->message('http_gate_confirmed', $this->locale))
            ->addOption('absence-confirmed', null, InputOption::VALUE_NONE, $this->messages->message('absence_confirmed', $this->locale))
            ->addOption('locale', null, InputOption::VALUE_REQUIRED, $this->messages->message('locale', $this->locale), $this->locale);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $locale = $this->messages->normalizeLocale((string) $input->getOption('locale'));
        try {
            if (!$input->getOption('http-gate-confirmed')) {
                $output->writeln(OutputFormatter::escape($this->messages->message('http_gate_required', $locale)));
                return Command::FAILURE;
            }
            $this->runner->run(
                $this->backend,
                $this->storageRoot,
                $this->connection,
                (string) $input->getArgument('action'),
                (string) $input->getArgument('id'),
                (bool) $input->getOption('writers-stopped'),
                (bool) $input->getOption('volume-confirmed'),
                (bool) $input->getOption('absence-confirmed'),
                projectionExposure: $this->projectionExposure,
            );
            $output->writeln(OutputFormatter::escape($this->messages->message('success', $locale)));
            return Command::SUCCESS;
        } catch (\Throwable $error) {
            // Do not leak arbitrary DB, filesystem or maintenance exceptions.
            $output->writeln(OutputFormatter::escape($this->messages->errorMessage($error, $locale)));
            return Command::FAILURE;
        }
    }

}
