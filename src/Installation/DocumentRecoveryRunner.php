<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Installation;

use Doctrine\DBAL\Connection;
use SymSvel\Module\Contents\Editorial\EditorialDocuments;
use SymSvel\Module\Contents\Persistence\ContentRepository;
use SymSvel\Module\Documents\DocumentService;
use SymSvel\Module\Documents\Storage\StorageUrlResolver;
use SymSvel\Module\Users\Recovery\UserAvatarRecovery;
use SymSvel\Module\Users\Service\UserAvatarRelations;
use SymSvel\Module\Documents\Persistence\DocumentRepository;
use SymSvel\Module\Documents\Recovery\DocumentRecovery;
use SymSvel\Module\Documents\Storage\LocalStorageOperator;

/**
 * @internal Synchronous recovery orchestration; no HTTP route or batch cleanup.
 * Documents owns the recovery decisions and metadata/physical operations.
 */
final class DocumentRecoveryRunner
{
    public function __construct(
        private readonly TechnicalMaintenanceState $maintenance = new TechnicalMaintenanceState(),
        private readonly DocumentStorageProvisioner $provisioner = new DocumentStorageProvisioner(),
    ) {
    }

    /**
     * The caller must pass the actual project connection and configured root.
     * Confirmations are operator assertions, not automatic discovery of workers,
     * mount identity, backups or HTTP gate compatibility.
     */
    public function run(
        string $backend,
        string $configuredRoot,
        Connection $connection,
        string $action,
        string $id,
        bool $writersStopped,
        bool $volumeConfirmed,
        bool $absenceConfirmed = false,
        int $timeoutSeconds = 120,
    ): void {
        if (PHP_SAPI !== 'cli' || !$writersStopped) {
            throw new \DomainException('documents.recovery.writers_not_confirmed');
        }
        if (!$volumeConfirmed) {
            throw new \DomainException('documents.recovery.volume_not_confirmed');
        }
        if (!in_array($action, ['recover-creation', 'discard-missing-creation', 'resume-deletion', 'acknowledge-missing-deletion', 'abandon-avatar', 'cleanup-avatar', 'cleanup-content-image'], true)
            || 1 !== preg_match('/\A[0-9a-f]{32}\z/D', $id)) {
            throw new \InvalidArgumentException('documents.recovery.invalid_action');
        }
        $needsAbsence = in_array($action, ['discard-missing-creation', 'acknowledge-missing-deletion'], true);
        if ($needsAbsence && !$absenceConfirmed) {
            throw new \DomainException('documents.recovery.absence_not_confirmed');
        }
        if (!class_exists(DocumentRecovery::class) || !class_exists(LocalStorageOperator::class)) {
            throw new \DomainException('documents.recovery.module_unavailable');
        }
        $avatar = in_array($action, ['abandon-avatar', 'cleanup-avatar'], true);
        if ($avatar && !class_exists(UserAvatarRecovery::class)) {
            throw new \DomainException('users.avatar.module_unavailable');
        }
        $contents = $action === 'cleanup-content-image';
        if ($contents) self::assertContentsRecoveryAvailable();
        $canonical = realpath($backend);
        if (false === $canonical || is_link($backend) || !is_dir($canonical) || 'backend' !== basename($canonical)) {
            throw new \RuntimeException('documents.provision.invalid_backend');
        }
        // Refuse an incomplete baseline; actual HTTP qualification remains an
        // operational precondition, not something file presence can prove.
        foreach (['public/index.php', 'src/Maintenance/TechnicalMaintenance.php'] as $relative) {
            $path = $canonical.'/'.$relative;
            if (is_link($path) || !is_file($path) || !is_readable($path)) {
                throw new \DomainException('documents.recovery.baseline_unavailable');
            }
        }

        $this->maintenance->withQuiescedRequests(dirname($canonical), $writersStopped, function () use ($canonical, $configuredRoot, $connection, $action, $id, $avatar, $contents, $absenceConfirmed): void {
            // Validate and probe the exact volume only once exclusion is held.
            $root = $this->provisioner->qualifyExisting($canonical, $configuredRoot);
            if ($contents) {
                self::contentsRecovery($connection, $root)->resumeImagePurge($id, $absenceConfirmed);
                return;
            }
            if ($avatar) {
                $recovery = self::avatarRecovery($connection, $root);
                match ($action) {
                    'abandon-avatar' => $recovery->abandon($id, $absenceConfirmed),
                    'cleanup-avatar' => $recovery->cleanup($id, $absenceConfirmed),
                };
                return;
            }
            $recovery = new DocumentRecovery(new DocumentRepository($connection), new LocalStorageOperator($root));
            match ($action) {
                'recover-creation' => $recovery->recoverCreation($id),
                'discard-missing-creation' => $recovery->discardConfirmedMissingCreation($id),
                'resume-deletion' => $recovery->resumeDeletion($id),
                'acknowledge-missing-deletion' => $recovery->acknowledgeConfirmedMissingDeletion($id),
            };
        }, $timeoutSeconds);
    }

    /** Refuse old optional module versions rather than calling an absent method. */
    public static function assertContentsRecoveryAvailable(): void
    {
        if (!class_exists(EditorialDocuments::class) || !method_exists(EditorialDocuments::class, 'resumeImagePurge')
            || !method_exists(EditorialDocuments::class, 'purgeIds')
            || !class_exists(ContentRepository::class) || !class_exists(DocumentRecovery::class)) {
            throw new \DomainException('contents.documents.module_unavailable');
        }
    }

    /** @internal Compose the existing Contents-owned primitive; no writes here. */
    public static function contentsRecovery(Connection $connection, string $root): EditorialDocuments
    {
        self::assertContentsRecoveryAvailable();
        $repository = new DocumentRepository($connection);
        $storage = new LocalStorageOperator($root);
        $documents = new DocumentService($repository, $storage, new StorageUrlResolver('https://recovery.invalid'));
        return new EditorialDocuments($connection, new ContentRepository($connection), $documents, new DocumentRecovery($repository, $storage));
    }

    /** @internal Compose the optional Users-owned primitive; no writes here. */
    public static function avatarRecovery(Connection $connection, string $root): UserAvatarRecovery
    {
        if (!class_exists(UserAvatarRecovery::class) || !class_exists(DocumentRecovery::class)) {
            throw new \DomainException('users.avatar.module_unavailable');
        }
        $repository = new DocumentRepository($connection);
        $storage = new LocalStorageOperator($root);
        // Only private document operations are exposed by this recovery path.
        // The resolver is never used to generate a public URL.
        $documents = new DocumentService($repository, $storage, new StorageUrlResolver('https://recovery.invalid'));

        return new UserAvatarRecovery(
            $connection, $documents, new DocumentRecovery($repository, $storage),
            new UserAvatarRelations($connection, $documents),
        );
    }
}
