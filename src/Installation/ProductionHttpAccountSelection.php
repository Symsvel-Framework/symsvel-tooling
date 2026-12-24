<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Installation;

use Symfony\Component\Process\Process;

/** Explicit first-install selection only; a process list never identifies a vhost. */
final class ProductionHttpAccountSelection
{
    /** Invoked by an interactive Composer event, never by HTTP or unattended CD.
     * @param callable(string): (?string) $ask
     * @param callable(string): void $write
     */
    public function prepareInitial(string $backend, callable $ask, callable $write): void
    {
        if (PHP_SAPI !== 'cli' || PHP_OS_FAMILY !== 'Linux'
            || !function_exists('posix_geteuid') || !function_exists('posix_getpwuid')
            || !function_exists('posix_getpwnam')) {
            return;
        }

        // Preserve the explicit override and the existing pre-provisioned/local
        // path. Never make a choice for an initialized or maintained project.
        $configured = getenv('SYMSVEL_PRODUCTION_HTTP_USER', true);
        $setup = dirname($backend).'/.symsvel/setup.json';
        if (($configured !== false && $configured !== '')
            || file_exists($setup) || is_link($setup)
            || (is_dir($backend.'/var/cache') && is_dir($backend.'/var/log'))) {
            return;
        }

        $deployment = posix_getpwuid(posix_geteuid());
        if ($deployment === false || $deployment['uid'] <= 0) {
            throw new \RuntimeException('runtime_permissions.invalid_account');
        }

        // Process visibility may be restricted on shared hosting. Manual entry
        // remains available even if ps is unavailable or no FPM worker is running.
        $processes = '';
        try {
            $process = new Process(['ps', '-eo', 'uid=,args=']);
            $process->setTimeout(5);
            $process->run();
            if ($process->isSuccessful()) {
                $processes = $process->getOutput();
            }
        } catch (\Exception) {
            // Detection is advisory; no account is inferred from its absence.
        }

        $name = $this->choose($deployment, $processes, $ask, $write);
        (new ProductionRuntimePermissions())->prepare($backend, $name);
        $write(ProductionRuntimePermissions::text('runtime_permissions.selected', null, ['%account%' => $name]));
    }

    /** @param array{name: string, uid: int} $deployment
     * @param callable(string): (?string) $ask
     * @param callable(string): void $write
     */
    public function choose(array $deployment, string $processes, callable $ask, callable $write): string
    {
        $accounts = [$deployment];
        $seen = [$deployment['uid'] => true];
        foreach (preg_split('/\R/', $processes) ?: [] as $line) {
            if (!preg_match('~^\s*(\d+)\s+php-fpm(?:[0-9.]+)?: pool\s+\S.*$~D', $line, $match)) {
                continue;
            }
            $uid = (int) $match[1];
            if ($uid <= 0 || isset($seen[$uid])) {
                continue;
            }
            $seen[$uid] = true;
            $account = posix_getpwuid($uid);
            if ($account !== false && self::validName($account['name'])) {
                $accounts[] = $account;
            }
        }

        $write(ProductionRuntimePermissions::text('runtime_permissions.choose_intro'));
        foreach ($accounts as $index => $account) {
            $key = $index === 0 ? 'runtime_permissions.choice_deployment' : 'runtime_permissions.choice_fpm';
            $write(ProductionRuntimePermissions::text($key, null, [
                '%number%' => (string) ($index + 1),
                '%account%' => $account['name'],
                '%uid%' => (string) $account['uid'],
            ]));
        }
        $write(ProductionRuntimePermissions::text('runtime_permissions.choice_manual'));
        $answer = trim((string) $ask(ProductionRuntimePermissions::text('runtime_permissions.choose_prompt')));
        $expectedUid = null;
        if ($answer === 'm') {
            $name = trim((string) $ask(ProductionRuntimePermissions::text('runtime_permissions.manual_prompt')));
        } elseif (ctype_digit($answer) && (string) (int) $answer === $answer && isset($accounts[(int) $answer - 1])) {
            $selection = $accounts[(int) $answer - 1];
            $name = $selection['name'];
            $expectedUid = $selection['uid'];
        } else {
            throw new \RuntimeException('runtime_permissions.selection_cancelled');
        }
        $account = self::validName($name) ? posix_getpwnam($name) : false;
        if ($account === false || $account['uid'] <= 0
            || ($expectedUid !== null && $account['uid'] !== $expectedUid)) {
            throw new \RuntimeException('runtime_permissions.invalid_account');
        }
        return $account['name'];
    }

    private static function validName(string $name): bool
    {
        return preg_match('/^[a-zA-Z_][a-zA-Z0-9_.-]*[$]?$/D', $name) === 1;
    }
}
