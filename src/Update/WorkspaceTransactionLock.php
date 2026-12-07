<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Update;

use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;

/**
 * Exclusive, cooperative development transaction guard.
 *
 * The permanent file is outside the component/source snapshots. A non-empty
 * file left by an interrupted process prevents a new transaction even when the
 * operating system has released flock and a descendant may still be running.
 */
final class WorkspaceTransactionLock
{
    /** @param resource $handle */
    private function __construct(
        private readonly string $backend,
        private readonly string $path,
        private mixed $handle,
    ) {}

    private function __clone() {}

    /** @param callable(self):void $operation */
    public static function run(string $backend, callable $operation): void
    {
        self::withFile($backend, true, static function (self $lock) use ($operation): void {
            if ($lock->marker() !== null) {
                throw self::error('interrupted');
            }
            // Publish a distinct identity before mutation. An acknowledgement
            // of an earlier interruption cannot clear a later transaction.
            $marker = 'active:'.bin2hex(random_bytes(16))."\n";
            if (!rewind($lock->handle) || fwrite($lock->handle, $marker) !== strlen($marker) || !fflush($lock->handle)) {
                throw self::error('unavailable');
            }
            $recoveryRequired = false;
            try {
                $operation($lock);
            } catch (WorkspaceRecoveryRequired $failure) {
                $recoveryRequired = true;
                throw $failure;
            } finally {
                $lock->assertFileIdentity();
                if (!$recoveryRequired) {
                    $lock->clearMarker();
                }
            }
        });
    }

    /** Read-only inspection; never create a missing lock. */
    public static function interruptedTransaction(string $backend): ?string
    {
        return self::withFile($backend, false, static fn (self $lock): ?string => $lock->marker());
    }

    /** @return array{id:string,evidence:list<array{directory:string,state:string,archive:string}>}|null */
    public static function recoveryStatus(string $backend): ?array
    {
        return self::withFile($backend, false, static function (self $lock): ?array {
            $id = $lock->marker();
            if ($id === null) {
                return null;
            }
            return ['id'=>$id, 'evidence'=>WorkspaceRecoveryEvidence::inspect($lock->backend, $id)];
        });
    }

    /**
     * Acknowledge only an exact interrupted transaction after manual recovery.
     * This is not a restore procedure and never removes checkpoint evidence.
     */
    public static function acknowledge(string $backend, string $transaction, bool $writersStopped, bool $verifiedWorkspace, bool $verifiedDatabase = false): void
    {
        if (!$writersStopped || !$verifiedWorkspace || !preg_match('/^[a-f0-9]{32}$/D', $transaction)) {
            throw self::error('verification_required');
        }
        $acknowledged = self::withFile($backend, false, static function (self $lock) use ($transaction, $verifiedDatabase): bool {
            if ($lock->marker() !== $transaction) {
                throw self::error('identity_mismatch');
            }
            $directory = dirname($lock->path);
            foreach (['maintenance.json', 'production-migrations.json', 'migration-recovery.json', 'module-removal-recovery.json'] as $name) {
                $path = $directory.'/'.$name;
                clearstatcache(true, $path);
                if (is_link($path) || file_exists($path)) {
                    throw self::error('pending_recovery');
                }
            }
            // The operator may have recovered from a different trusted backup.
            // Neither the presence nor hash of the old dump proves recovery.
            if (WorkspaceRecoveryEvidence::inspect($lock->backend, $transaction, false) !== [] && !$verifiedDatabase) {
                throw self::error('database_verification_required');
            }
            $lock->clearMarker();
            return true;
        });
        if ($acknowledged !== true) {
            throw self::error('identity_mismatch');
        }
    }

    private function marker(): ?string
    {
        $stat = fstat($this->handle);
        if ($stat === false) {
            throw self::error('unavailable');
        }
        if ($stat['size'] === 0) {
            return null;
        }
        if ($stat['size'] !== 40 || !rewind($this->handle)) {
            throw self::error('invalid_marker');
        }
        $marker = fread($this->handle, 40);
        if (!is_string($marker) || !preg_match('/^active:([a-f0-9]{32})\n$/D', $marker, $matches)) {
            throw self::error('invalid_marker');
        }
        return $matches[1];
    }

    private function clearMarker(): void
    {
        $this->assertFileIdentity();
        if (!ftruncate($this->handle, 0) || !fflush($this->handle)) {
            throw self::error('release_failed');
        }
    }

    /** @template T @param callable(self):T $operation @return T|null */
    private static function withFile(string $backend, bool $create, callable $operation): mixed
    {
        if (is_link($backend)) {
            throw self::error('unsafe');
        }
        $backend = realpath($backend);
        if ($backend === false || basename($backend) !== 'backend' || !is_dir($backend)) {
            throw self::error('unsafe');
        }
        $directory = dirname($backend).'/.symsvel';
        if (is_link($directory) || (file_exists($directory) && !is_dir($directory))) {
            throw self::error('unsafe');
        }
        if (!$create && !is_dir($directory)) {
            return null;
        }
        // Match SetupState's directory creation policy; do not change existing ACLs.
        if (!is_dir($directory) && !@mkdir($directory, 0775) && !is_dir($directory)) {
            throw self::error('unavailable');
        }
        if (is_link($directory)) {
            throw self::error('unsafe');
        }
        $path = $directory.'/development-transaction.lock';
        clearstatcache(true, $path);
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw self::error('unsafe');
        }
        if (!$create && !file_exists($path)) {
            return null;
        }
        $handle = $create ? @fopen($path, 'x+b') : false;
        $created = $handle !== false;
        if (!$created) {
            clearstatcache(true, $path);
            if (is_link($path) || !is_file($path)) {
                throw self::error('unsafe');
            }
            $handle = @fopen($path, 'r+b');
        }
        if ($handle === false) {
            throw self::error('unavailable');
        }

        $lock = new self($backend, $path, $handle);
        try {
            $lock->assertFileIdentity();
            if ($created && PHP_OS_FAMILY !== 'Windows' && !@chmod($path, 0600)) {
                throw self::error('unavailable');
            }
            if (!@flock($handle, LOCK_EX | LOCK_NB)) {
                throw self::error('busy');
            }
            $lock->assertFileIdentity();
            return $operation($lock);
        } finally {
            fclose($handle);
            $lock->handle = null;
        }
    }

    /** A nested caller must pass the live guard, not acquire a second lock. */
    public function transactionId(string $backend): string
    {
        $this->assertHeldFor($backend);
        return $this->marker() ?? throw self::error('not_held');
    }

    public function assertHeldFor(string $backend): void
    {
        if (!is_resource($this->handle) || realpath($backend) !== $this->backend) {
            throw self::error('not_held');
        }
        $this->assertFileIdentity();
    }

    private function assertFileIdentity(): void
    {
        clearstatcache(true, $this->path);
        if (is_link(dirname($this->path)) || is_link($this->path) || !is_file($this->path)) {
            throw self::error('unsafe');
        }
        $opened = fstat($this->handle);
        $current = @lstat($this->path);
        if ($opened === false || $current === false
            || ($opened['mode'] & 0170000) !== 0100000
            || ($current['mode'] & 0170000) !== 0100000
            || $opened['nlink'] > 1 || $current['nlink'] > 1
            || $opened['dev'] !== $current['dev'] || $opened['ino'] !== $current['ino']) {
            throw self::error('unsafe');
        }
    }

    private static function error(string $key): WorkspaceTransactionLockException
    {
        $locale = getenv('LC_ALL') ?: (getenv('LC_MESSAGES') ?: (getenv('LANG') ?: 'en'));
        return new WorkspaceTransactionLockException($key, self::message($key, $locale));
    }

    public static function message(string $key, string $locale, array $parameters = []): string
    {
        $locale = preg_match('/^fr(?:$|[_\-.@])/i', $locale) ? 'fr' : 'en';
        $translator = new Translator($locale);
        $translator->setFallbackLocales(['en']);
        $translator->addLoader('array', new ArrayLoader());
        foreach (['en', 'fr'] as $language) {
            $translator->addResource('array', require dirname(__DIR__, 2).'/translations/workspace_transaction.'.$language.'.php', $language);
        }
        return $translator->trans($key, $parameters);
    }
}
