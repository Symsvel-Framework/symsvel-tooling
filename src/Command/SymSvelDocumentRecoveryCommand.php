<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Command;

use Doctrine\DBAL\Connection;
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
    public function __construct(
        #[Autowire('%kernel.project_dir%')] private readonly string $backend,
        #[Autowire('%env(STORAGE_ROOT)%')] private readonly string $storageRoot,
        private readonly Connection $connection,
        private readonly TranslatorInterface $translator,
        #[Autowire('%kernel.default_locale%')] private readonly string $locale = 'en',
        private readonly DocumentRecoveryRunner $runner = new DocumentRecoveryRunner(),
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setDescription($this->message('description', $this->locale))
            ->addArgument('action', InputArgument::REQUIRED, $this->message('action', $this->locale))
            ->addArgument('id', InputArgument::REQUIRED, $this->message('id', $this->locale))
            ->addOption('writers-stopped', null, InputOption::VALUE_NONE, $this->message('writers_stopped', $this->locale))
            ->addOption('volume-confirmed', null, InputOption::VALUE_NONE, $this->message('volume_confirmed', $this->locale))
            ->addOption('http-gate-confirmed', null, InputOption::VALUE_NONE, $this->message('http_gate_confirmed', $this->locale))
            ->addOption('absence-confirmed', null, InputOption::VALUE_NONE, $this->message('absence_confirmed', $this->locale))
            ->addOption('locale', null, InputOption::VALUE_REQUIRED, $this->message('locale', $this->locale), $this->locale);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $locale = $this->normalizeLocale((string) $input->getOption('locale'));
        try {
            if (!$input->getOption('http-gate-confirmed')) {
                $output->writeln(OutputFormatter::escape($this->message('http_gate_required', $locale)));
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
            );
            $output->writeln(OutputFormatter::escape($this->message('success', $locale)));
            return Command::SUCCESS;
        } catch (\Throwable $error) {
            // Do not leak arbitrary DB, filesystem or maintenance exceptions.
            $output->writeln(OutputFormatter::escape($this->errorMessage($error, $locale)));
            return Command::FAILURE;
        }
    }

    private function normalizeLocale(string $locale): string
    {
        return str_starts_with(strtolower(str_replace('-', '_', $locale)), 'fr_') || strtolower($locale) === 'fr'
            ? 'fr' : 'en';
    }

    private function message(string $name, string $locale): string
    {
        $key = 'documents.cli.'.$name;
        $locale = $this->normalizeLocale($locale);
        $text = $this->translator->trans($key, [], 'documents_recovery_cli', $locale);

        return $text !== $key ? $text : $this->translator->trans($key, [], 'documents_recovery_cli', 'en');
    }

    private function errorMessage(\Throwable $error, string $locale): string
    {
        $key = $error->getMessage();
        if (1 === preg_match('/\Adocuments\.(recovery|provision|lifecycle|storage|metadata)\.[a-z_]+\z/D', $key, $matches)) {
            $domain = match ($matches[1]) {
                'recovery' => 'documents_recovery',
                'provision' => 'documents_provision',
                default => 'documents',
            };
            foreach (array_unique([$locale, 'en']) as $language) {
                $translated = $this->translator->trans($key, [], $domain, $language);
                if ($translated !== $key) {
                    return $translated;
                }
            }
        }

        return $this->message('failure', $locale);
    }
}
