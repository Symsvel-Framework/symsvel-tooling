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
        $handle = @fopen($path, 'x+b');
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
            $stat = fstat($handle);
            if ($stat === false) {
                throw self::error('unavailable');
            }
            if ($stat['size'] !== 0) {
                throw self::error('interrupted');
            }
            // Publish before the first workspace mutation; never truncate on open.
            $marker = "active\n";
            if (!rewind($handle) || fwrite($handle, $marker) !== strlen($marker) || !fflush($handle)) {
                throw self::error('unavailable');
            }
            $recoveryRequired = false;
            try {
                $operation($lock);
            } catch (WorkspaceRecoveryRequired $failure) {
                $recoveryRequired = true;
                throw $failure;
            } finally {
                // An explicitly incomplete recovery is not a normal unwind:
                // preserve the marker alongside its checkpoints.
                $lock->assertFileIdentity();
                if (!$recoveryRequired && (!ftruncate($handle, 0) || !fflush($handle))) {
                    throw self::error('release_failed');
                }
            }
        } finally {
            fclose($handle);
            $lock->handle = null;
        }
    }

    /** A nested caller must pass the live guard, not acquire a second lock. */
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

    public static function message(string $key, string $locale): string
    {
        $locale = preg_match('/^fr(?:$|[_\-.@])/i', $locale) ? 'fr' : 'en';
        $translator = new Translator($locale);
        $translator->setFallbackLocales(['en']);
        $translator->addLoader('array', new ArrayLoader());
        foreach (['en', 'fr'] as $language) {
            $translator->addResource('array', require dirname(__DIR__, 2).'/translations/workspace_transaction.'.$language.'.php', $language);
        }
        return $translator->trans($key);
    }
}
