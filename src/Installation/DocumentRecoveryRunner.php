<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Installation;

use Doctrine\DBAL\Connection;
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
        if (!in_array($action, ['recover-creation', 'discard-missing-creation', 'resume-deletion', 'acknowledge-missing-deletion'], true)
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

        $this->maintenance->withQuiescedRequests(dirname($canonical), $writersStopped, function () use ($canonical, $configuredRoot, $connection, $action, $id): void {
            // Validate and probe the exact volume only once exclusion is held.
            $root = $this->provisioner->qualifyExisting($canonical, $configuredRoot);
            $recovery = new DocumentRecovery(new DocumentRepository($connection), new LocalStorageOperator($root));
            match ($action) {
                'recover-creation' => $recovery->recoverCreation($id),
                'discard-missing-creation' => $recovery->discardConfirmedMissingCreation($id),
                'resume-deletion' => $recovery->resumeDeletion($id),
                'acknowledge-missing-deletion' => $recovery->acknowledgeConfirmedMissingDeletion($id),
            };
        }, $timeoutSeconds);
    }
}
