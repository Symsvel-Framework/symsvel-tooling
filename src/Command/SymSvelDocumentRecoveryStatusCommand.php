<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Command;

use Doctrine\DBAL\Connection;
use SymSvel\Module\Documents\Persistence\DocumentRepository;
use SymSvel\Module\Documents\Recovery\DocumentRecovery;
use SymSvel\Module\Documents\Storage\LocalStorageOperator;
use SymSvel\Tooling\Installation\DocumentStorageProvisioner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsCommand(name: 'symsvel:documents:recovery:status')]
final class SymSvelDocumentRecoveryStatusCommand extends Command
{
    private readonly DocumentRecoveryMessages $messages;

    public function __construct(
        #[Autowire('%kernel.project_dir%')] private readonly string $backend,
        #[Autowire('%env(STORAGE_ROOT)%')] private readonly string $storageRoot,
        private readonly Connection $connection,
        TranslatorInterface $translator,
        #[Autowire('%kernel.default_locale%')] private readonly string $locale = 'en',
        private readonly DocumentStorageProvisioner $provisioner = new DocumentStorageProvisioner(),
    ) {
        $this->messages = new DocumentRecoveryMessages($translator);
        parent::__construct();
    }

    protected function configure(): void
    {
        $text = fn (string $key): string => $this->messages->message($key, $this->locale);
        $this->setDescription($text('status_description'))
            ->addArgument('kind', InputArgument::REQUIRED, $text('status_kind'))
            ->addArgument('id', InputArgument::OPTIONAL, $text('status_id'))
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, $text('status_limit'))
            ->addOption('after', null, InputOption::VALUE_REQUIRED, $text('status_after'))
            ->addOption('locale', null, InputOption::VALUE_REQUIRED, $text('locale'), $this->locale);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $locale = $this->messages->normalizeLocale((string) $input->getOption('locale'));
        $write = static fn (string $text) => $output->writeln(OutputFormatter::escape($text));
        try {
            if (PHP_SAPI !== 'cli' || !class_exists(DocumentRecovery::class)) {
                throw new \DomainException('documents.recovery.module_unavailable');
            }
            $kind = $input->getArgument('kind');
            $id = $input->getArgument('id');
            $limit = $input->getOption('limit');
            $after = $input->getOption('after');
            if (!in_array($kind, ['creation', 'deletion'], true)
                || (null !== $id && (null !== $limit || null !== $after || 1 !== preg_match('/\A[0-9a-f]{32}\z/D', $id)))
                || (null !== $after && 1 !== preg_match('/\A[0-9a-f]{32}\z/D', $after))
                || (null !== $limit && 1 !== preg_match('/\A(?:[1-9][0-9]{0,2}|1000)\z/D', (string) $limit))) {
                throw new \InvalidArgumentException('documents.lifecycle.invalid_recovery_query');
            }
            $repository = new DocumentRepository($this->connection);
            $write($this->messages->message('status_advisory', $locale));
            if (null === $id) {
                // Metadata listing remains usable even with unmounted storage.
                // No probe, no filesystem mutation, no maintenance transition.
                $size = (int) ($limit ?? 100);
                $ids = 'creation' === $kind
                    ? $repository->pendingIds($size, $after)
                    : $repository->deletionIds($size, $after);
                if ([] === $ids) {
                    $write($this->messages->message('status_empty', $locale));
                }
                foreach ($ids as $entry) {
                    $write($entry);
                }
                if (count($ids) === $size) {
                    $write($this->messages->message('status_next', $locale).' --after='.end($ids));
                }

                return Command::SUCCESS;
            }

            // A missing or unreadable volume is not equivalent to absent bytes.
            $root = $this->provisioner->existingRoot($this->backend, $this->storageRoot);
            $recovery = new DocumentRecovery($repository, new LocalStorageOperator($root));
            $status = 'creation' === $kind ? $recovery->inspectCreation($id) : $recovery->inspectDeletion($id);
            $write($id.': '.$this->messages->message('status_'.$status->value, $locale));

            return Command::SUCCESS;
        } catch (\Throwable $error) {
            $write($this->messages->errorMessage($error, $locale));

            return Command::FAILURE;
        }
    }
}
