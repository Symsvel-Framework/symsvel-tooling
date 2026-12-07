<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Update;

/** Standalone adapter: works without booting a potentially inconsistent Symfony kernel. */
final class WorkspaceTransactionRecoveryCli
{
    /** @param list<string> $arguments @param callable(string):void $output @param callable(string):void $error */
    public function run(string $backend, string $operation, array $arguments, callable $output, callable $error): int
    {
        $locale = getenv('LC_ALL') ?: (getenv('LC_MESSAGES') ?: (getenv('LANG') ?: 'en'));
        $message = static fn (string $key, array $parameters = []): string => WorkspaceTransactionLock::message($key, $locale, $parameters);
        try {
            if ($operation === 'recovery:status') {
                if ($arguments !== []) {
                    $error($message('recovery_status_usage'));
                    return 2;
                }
                $id = WorkspaceTransactionLock::interruptedTransaction($backend);
                $output($id === null ? $message('recovery_idle') : $message('recovery_status', ['%id%' => $id]));
                return $id === null ? 0 : 1;
            }
            if ($operation !== 'recovery:finalize' || count($arguments) !== 3
                || !in_array('--writers-stopped', $arguments, true) || !in_array('--verified-workspace', $arguments, true)) {
                $error($message('recovery_finalize_usage'));
                return 2;
            }
            $ids = array_values(array_filter($arguments, static fn (string $arg): bool => str_starts_with($arg, '--transaction=')));
            if (count($ids) !== 1) {
                $error($message('recovery_finalize_usage'));
                return 2;
            }
            WorkspaceTransactionLock::acknowledge($backend, substr($ids[0], strlen('--transaction=')), true, true);
            $output($message('recovery_finalized'));
            return 0;
        } catch (WorkspaceTransactionLockException $failure) {
            $error($failure->getMessage());
            return 1;
        }
    }
}
