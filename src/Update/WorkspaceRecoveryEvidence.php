<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Update;

/** Read-only inspection under the existing development transaction guard. */
final class WorkspaceRecoveryEvidence
{
    /** @return list<array{directory:string,state:string,archive:string}> */
    public static function inspect(string $backend, string $transaction, bool $verifyArchive = true): array
    {
        $base = $backend.'/.symsvel/transactions';
        clearstatcache(true);
        if (is_link(dirname($base)) || is_link($base) || (file_exists($base) && !is_dir($base))) {
            throw self::error();
        }
        if (!is_dir($base)) {
            return [];
        }
        try {
            $entries = [];
            foreach (new \FilesystemIterator($base) as $entry) {
                $name = $entry->getFilename();
                if (!preg_match('/^[a-f0-9]{32}$/D', $name)) {
                    continue;
                }
                if ($entry->isLink() || !$entry->isDir()) {
                    throw self::error();
                }
                $directory = $entry->getPathname();
                $file = $directory.'/database-recovery.json';
                if (!file_exists($file) && !is_link($file)) {
                    continue;
                }
                $stat = @lstat($file);
                if (is_link($file) || !is_file($file) || $stat === false || $stat['nlink'] > 1
                    || $stat['size'] < 1 || $stat['size'] > 65536) {
                    throw self::error();
                }
                $journal = json_decode((string) @file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
                if (!is_array($journal) || ($journal['schema'] ?? null) !== 1
                    || !is_string($journal['transaction'] ?? null)
                    || !preg_match('/^[a-f0-9]{32}$/D', $journal['transaction'])) {
                    throw self::error();
                }
                if ($journal['transaction'] !== $transaction) {
                    continue; // Evidence from an earlier acknowledged transaction.
                }
                $state = $journal['state'] ?? null;
                if (!in_array($state, ['capturing', 'captured', 'restoring', 'database_restored', 'workspace_restored', 'committed'], true)
                    || !array_key_exists('checkpoint', $journal)) {
                    throw self::error();
                }
                $archive = 'archive_unavailable';
                if ($journal['checkpoint'] !== null) {
                    $saved = $journal['checkpoint'];
                    if (!is_array($saved) || !is_string($saved['file'] ?? null)
                        || !preg_match('/^\.database-[A-Za-z0-9._-]+$/D', $saved['file'])
                        || !is_string($saved['sha256'] ?? null)
                        || !preg_match('/^[a-f0-9]{64}$/D', $saved['sha256'])) {
                        throw self::error();
                    }
                    $path = $directory.'/'.$saved['file'];
                    $stat = @lstat($path);
                    if ($verifyArchive) {
                        $archive = !is_link($path) && is_file($path) && $stat !== false
                            && $stat['nlink'] === 1 && $stat['size'] > 0
                            && @hash_file('sha256', $path) === $saved['sha256']
                            ? 'archive_verified' : 'archive_unavailable';
                    }
                } elseif ($state !== 'capturing') {
                    throw self::error();
                }
                $entries[] = ['directory'=>$name, 'state'=>$state, 'archive'=>$archive];
            }
            usort($entries, static fn (array $a, array $b): int => strcmp($a['directory'], $b['directory']));
            return $entries;
        } catch (\Throwable) {
            throw self::error();
        }
    }

    private static function error(): WorkspaceTransactionLockException
    {
        $locale = getenv('LC_ALL') ?: (getenv('LC_MESSAGES') ?: (getenv('LANG') ?: 'en'));
        return new WorkspaceTransactionLockException('invalid_recovery_evidence',
            WorkspaceTransactionLock::message('invalid_recovery_evidence', $locale));
    }
}
