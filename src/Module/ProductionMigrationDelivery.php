<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Module;

use Doctrine\DBAL\Connection;
use SymSvel\Tooling\Installation\SetupState;
use SymSvel\Tooling\Update\WorkspaceDatabaseBackup;

/** Deploys already assembled migrations; Doctrine remains the execution ledger. */
final class ProductionMigrationDelivery
{
    public function __construct(
        private readonly ModuleMigrationRegistry $registry = new ModuleMigrationRegistry(),
        private readonly ModuleMigrationDiff $diff = new ModuleMigrationDiff(),
        private readonly VersionedModuleMigrationReader $reader = new VersionedModuleMigrationReader(),
        private readonly WorkspaceDatabaseBackup $backup = new WorkspaceDatabaseBackup(),
    ) {
    }

    /** @param list<array{module:string,name:string,path:string,sha256:string}> $sources
     * @param callable():void $migrate
     * @param callable():void $synchronize
     */
    public function deliver(
        string $backend,
        Connection $connection,
        string $databaseUrl,
        array $sources,
        callable $migrate,
        callable $synchronize,
        bool $verifiedDatabase = false,
    ): string {
        $workspace = dirname($backend);
        if (basename($backend) !== 'backend' || (new SetupState())->read($workspace) !== SetupState::COMPLETED) {
            throw new \DomainException('Production delivery requires a completed Setup.');
        }
        foreach ([$backend.'/.env.local', $backend.'/.symsvel', $backend.'/.symsvel/transactions'] as $path) {
            if (is_link($path)) {
                throw new \RuntimeException('Unsafe production deployment path.');
            }
        }
        if (!is_file($backend.'/.env.local') || !is_readable($backend.'/.env.local')) {
            throw new \RuntimeException('Production environment is missing or unreadable.');
        }
        $directory = $workspace.'/.symsvel';
        foreach (['migration-recovery.json', 'module-removal-recovery.json'] as $name) {
            if (file_exists($directory.'/'.$name) || is_link($directory.'/'.$name)) {
                throw new \RuntimeException('Unresolved migration or removal recovery.');
            }
        }
        $lockPath = $directory.'/production-migrations.lock';
        if (is_link($lockPath) || (file_exists($lockPath) && !is_file($lockPath))) {
            throw new \RuntimeException('Unsafe deployment lock.');
        }
        $lock = fopen($lockPath, 'c');
        if ($lock === false) {
            throw new \RuntimeException('Unable to open deployment lock.');
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new \RuntimeException('Production migration delivery already running.');
            }
            return $this->run($backend, $connection, $databaseUrl, $sources, $migrate, $synchronize, $verifiedDatabase);
        } finally {
            fclose($lock);
        }
    }

    private function run(string $backend, Connection $connection, string $databaseUrl, array $sources, callable $migrate, callable $synchronize, bool $verifiedDatabase): string
    {
        $workspace = dirname($backend);
        $registered = $this->registry->read($workspace);
        $changes = $this->diff->compare($sources, $registered);
        if ($changes['removed'] !== []) {
            throw new \DomainException('Missing integrated sources. Module removal requires its separate recovery-safe procedure.');
        }
        $entries = [];
        foreach ($sources as $source) {
            $migration = $this->reader->read($backend, $source);
            $entries += $migration['entries'];
        }
        ksort($entries, SORT_STRING);
        foreach ($registered as $key => $receipt) {
            if (($entries[$key] ?? null) !== $receipt) {
                throw new \DomainException('Versioned migration differs from its production receipt: '.$key);
            }
        }
        // Include native and project migrations in the immutable deployment plan.
        $files = [];
        $directory = $backend.'/migrations';
        if (!is_dir($directory) || is_link($directory)) {
            throw new \RuntimeException('Missing or unsafe Doctrine migration directory.');
        }
        foreach (new \DirectoryIterator($directory) as $file) {
            if ($file->isDot() || in_array($file->getFilename(), ['.gitignore', '.gitkeep', '.DS_Store'], true)) {
                continue;
            }
            if ($file->isLink() || !$file->isFile()
                || !preg_match('/^(Version[0-9]{14})\.php$/D', $file->getFilename(), $match)) {
                throw new \RuntimeException('Unexpected versioned Doctrine migration file.');
            }
            $hash = hash_file('sha256', $file->getPathname());
            if ($hash === false) {
                throw new \RuntimeException('Unable to read versioned migration.');
            }
            $files['DoctrineMigrations\\'.$match[1]] = $hash;
        }
        ksort($files, SORT_STRING);
        $executed = $this->executed($connection);
        foreach ($registered as $receipt) {
            if (!isset($executed[$receipt['doctrine']])) {
                throw new \DomainException('Production receipt has no executed Doctrine version.');
            }
        }
        foreach ($executed as $version => $_) {
            if (!isset($files[$version])) {
                throw new \DomainException('Executed Doctrine migration missing from release: '.$version);
            }
        }
        $journal = $workspace.'/.symsvel/production-migrations.json';
        $fingerprint = hash('sha256', json_encode([$entries, $files], JSON_THROW_ON_ERROR));
        if (is_link($journal) || (file_exists($journal) && !is_file($journal))) {
            throw new \RuntimeException('Unsafe production deployment journal.');
        }
        if (is_file($journal)) {
            $state = json_decode((string) file_get_contents($journal), true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($state) || ($state['schema'] ?? null) !== 1
                || ($state['fingerprint'] ?? null) !== $fingerprint
                || !is_string($state['backup'] ?? null)
                || dirname($state['backup']) !== $backend.'/.symsvel/transactions'
                || is_link($state['backup']) || !is_file($state['backup']) || filesize($state['backup']) === 0) {
                throw new \RuntimeException('Interrupted delivery requires the same migration plan and its intact backup.');
            }
            if (array_diff_key($files, $executed) !== [] && !$verifiedDatabase) {
                throw new \RuntimeException('Interrupted migration delivery: inspect SQL state before retrying with --verified-db.');
            }
            $backupPath = $state['backup'];
        } else {
            // The configured URL is the same resolved parameter used by Doctrine.
            // Never restore a production database automatically.
            $checkpoint = $this->backup->capture($backend, $databaseUrl);
            $backupPath = $checkpoint['path'];
            $temporary = tempnam(dirname($journal), '.production-');
            if ($temporary === false) {
                throw new \RuntimeException('Unable to prepare deployment journal.');
            }
            try {
                if (!chmod($temporary, 0600) || file_put_contents($temporary, json_encode([
                    'schema' => 1,
                    'fingerprint' => $fingerprint,
                    'backup' => $backupPath,
                ], JSON_THROW_ON_ERROR)."\n") === false || !rename($temporary, $journal)) {
                    throw new \RuntimeException('Unable to publish deployment journal.');
                }
            } finally {
                if (is_file($temporary)) {
                    unlink($temporary);
                }
            }
        }

        // Do not invoke Doctrine again when all versions have already succeeded.
        if (array_diff_key($files, $executed) !== []) {
            $migrate();
        }
        $confirmed = $this->executed($connection);
        if (array_diff_key($files, $confirmed) !== []) {
            throw new \RuntimeException('Doctrine has not confirmed every versioned migration.');
        }
        // No receipt is written before the corresponding Doctrine metadata exists.
        $this->registry->write($workspace, $entries);
        $synchronize();
        if (!unlink($journal)) {
            throw new \RuntimeException('Delivery succeeded but journal cleanup failed; retry the same release.');
        }
        // Keep the checkpoint for operator-controlled retention and recovery.
        return $backupPath;
    }

    /** @return array<string,true> */
    private function executed(Connection $connection): array
    {
        return array_fill_keys(array_map('strval', $connection->fetchFirstColumn(
            'SELECT version FROM doctrine_migration_versions',
        )), true);
    }
}
