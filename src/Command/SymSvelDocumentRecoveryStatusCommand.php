<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Command;

use Doctrine\DBAL\Connection;
use SymSvel\Module\Contents\Publication\ContentExposure;
use SymSvel\Module\Documents\Persistence\DocumentRepository;
use SymSvel\Module\Documents\Recovery\DocumentRecovery;
use SymSvel\Module\Documents\Storage\LocalStorageOperator;
use SymSvel\Tooling\Installation\DocumentStorageProvisioner;
use SymSvel\Tooling\Installation\DocumentRecoveryRunner;
use SymSvel\Module\Users\Recovery\UserAvatarRecovery;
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
        private readonly ?ContentExposure $projectionExposure = null,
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
            if (!in_array($kind, ['creation', 'deletion', 'avatar', 'content-image', 'content-projection'], true)
                || (null !== $id && (null !== $limit || null !== $after || 1 !== preg_match('/\A[0-9a-f]{32}\z/D', $id)))
                || (null !== $after && 1 !== preg_match('/\A[0-9a-f]{32}\z/D', $after))
                || (null !== $limit && 1 !== preg_match('/\A(?:[1-9][0-9]{0,2}|1000)\z/D', (string) $limit))) {
                throw new \InvalidArgumentException('documents.lifecycle.invalid_recovery_query');
            }
            if ($kind === 'content-projection' && $limit!==null && (int)$limit>100) {
                throw new \InvalidArgumentException('documents.lifecycle.invalid_recovery_query');
            }
            if ($kind === 'avatar' && !class_exists(UserAvatarRecovery::class)) {
                throw new \DomainException('users.avatar.module_unavailable');
            }
            // Avatar inspection needs the actual volume, including listing.
            // Documents-only metadata listing retains its offline behavior.
            $avatar = $kind === 'avatar'
                ? DocumentRecoveryRunner::avatarRecovery($this->connection, $this->provisioner->existingRoot($this->backend, $this->storageRoot))
                : null;
            $contents = null;
            if ($kind === 'content-image') {
                DocumentRecoveryRunner::assertContentsRecoveryAvailable();
                $contents = DocumentRecoveryRunner::contentsRecovery($this->connection, $this->provisioner->existingRoot($this->backend, $this->storageRoot));
            }
            $repository = new DocumentRepository($this->connection);
            $write($this->messages->message('status_advisory', $locale));
            if ($kind==='content-projection') {
                DocumentRecoveryRunner::assertProjectionRecoveryAvailable($this->projectionExposure);
                [$journal,$recovery]=DocumentRecoveryRunner::projectionServices($this->connection,
                    $this->provisioner->existingRoot($this->backend,$this->storageRoot),$this->projectionExposure);
                if ($id===null) {
                    $size=(int)($limit??100);
                    $ids=$journal->attemptIds($size,$after);
                    if ($ids===[]) $write($this->messages->message('status_empty',$locale));
                    foreach ($ids as $entry) $write($entry);
                    if (count($ids)===$size) $write($this->messages->message('status_next',$locale).' --after='.end($ids));
                    return Command::SUCCESS;
                }
                $report=$recovery->inspect($id);
                if ($report===null) {
                    $write($id.': '.$this->messages->message('status_not_found',$locale));
                    return Command::SUCCESS;
                }
                $write($id.': '.$this->messages->message('projection_phase_'.$report['attempt']['state'],$locale));
                $write($this->messages->message('projection_destinations',$locale).': '.count($report['destinations']));
                if ($report['native']!==null) {
                    $native=$report['native'];
                    $write($this->messages->message('projection_native_'.$native['state'],$locale));
                    $write($this->messages->message('projection_key',$locale).': '.$native['projection']->document->storageKey);
                    $write($this->messages->message('projection_source',$locale).': '.$this->messages->message('status_'.$native['source']->value,$locale));
                    $write($this->messages->message('projection_public',$locale).': '.$this->messages->message('status_'.$native['public']->value,$locale));
                } elseif ($report['withdrawal']!==null) {
                    $intent=$repository->findDeletion($id) ?? throw new \DomainException('contents.documents.recovery_conflict');
                    $write($this->messages->message('projection_key',$locale).': '.$intent->storageKey);
                    $write($this->messages->message('projection_public',$locale).': '.$this->messages->message('status_'.$report['withdrawal']->value,$locale));
                } else {
                    $write($this->messages->message('projection_no_native',$locale));
                }
                return Command::SUCCESS;
            }
            if (null === $id) {
                // Metadata listing remains usable even with unmounted storage.
                // No probe, no filesystem mutation, no maintenance transition.
                $size = (int) ($limit ?? 100);
                $ids = match ($kind) {
                    'creation' => $repository->pendingIds($size, $after),
                    'deletion' => $repository->deletionIds($size, $after),
                    'avatar' => $avatar->operationIds($size, $after),
                    'content-image' => $contents->purgeIds($size, $after),
                };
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

            if ($avatar !== null) {
                $entry = $avatar->inspect($id);
                $write($id.': '.$this->messages->message('avatar_phase_'.$entry['phase'], $locale));
                $write($this->messages->message('avatar_owner', $locale).': '.$entry['user_id']);
                if ($entry['document_id'] !== null) {
                    $write($this->messages->message('avatar_document', $locale).': '.$entry['document_id']);
                }
                if ($entry['document_phase'] !== null) {
                    $write($this->messages->message('avatar_document_'.$entry['document_phase'], $locale));
                }
                $write($this->messages->message('status_'.$entry['status']->value, $locale));

                return Command::SUCCESS;
            }

            if ($contents !== null) {
                $entry = $contents->inspect($id);
                $intent = $entry['reservation']['deleting_document_id'] ?? null;
                if ($intent === null) {
                    $write($id.': '.$this->messages->message('status_not_found', $locale));
                    return Command::SUCCESS;
                }
                $write($id.': '.$this->messages->message('content_image_cleanup', $locale));
                $write($this->messages->message('content_image_document', $locale).': '.$intent);
                $evidence = $entry['evidence'];
                if ($evidence !== null) {
                    if ($evidence['id'] !== $intent) throw new \DomainException('contents.documents.recovery_conflict');
                    $write($this->messages->message('status_'.$evidence['status']->value, $locale));
                } else {
                    $write($this->messages->message('content_image_no_candidate', $locale));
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
