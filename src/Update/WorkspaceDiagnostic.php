<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Update;

use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;

/** Standalone development diagnostics, independent of the project kernel. */
final class WorkspaceDiagnostic
{
    private static ?Translator $translator = null;

    /** Keep the diagnostic contract alive across a Composer replacement of Tooling. */
    public static function prepare(): void
    {
        if (self::$translator !== null) {
            return;
        }
        class_exists(WorkspaceOperationException::class);
        class_exists(WorkspaceArgumentException::class);
        class_exists(WorkspaceDomainException::class);
        class_exists(WorkspaceRecoveryRequired::class);
        $translator = new Translator('en');
        $translator->setFallbackLocales(['en']);
        $translator->addLoader('array', new ArrayLoader());
        foreach (['en', 'fr'] as $language) {
            $translator->addResource('array', require dirname(__DIR__, 2).'/translations/workspace_diagnostic.'.$language.'.php', $language);
        }
        // Symfony loads catalogues lazily; materialize both before vendor mutation.
        $translator->trans('external_process', [], null, 'en');
        $translator->trans('external_process', [], null, 'fr');
        self::$translator = $translator;
    }

    public static function message(string $key, array $parameters = [], ?string $locale = null): string
    {
        self::prepare();
        $locale ??= getenv('LC_ALL') ?: (getenv('LC_MESSAGES') ?: (getenv('LANG') ?: 'en'));
        $locale = preg_match('/^fr(?:$|[_\-.@])/i', $locale) ? 'fr' : 'en';
        return self::$translator->trans($key, $parameters, null, $locale);
    }

    public static function error(string $key, array $parameters = [], ?\Throwable $previous = null): WorkspaceOperationException
    {
        return new WorkspaceOperationException($key, self::message($key, $parameters), $previous);
    }

    public static function argument(string $key, array $parameters = []): WorkspaceArgumentException
    {
        return new WorkspaceArgumentException($key, self::message($key, $parameters));
    }

    public static function domain(string $key, array $parameters = []): WorkspaceDomainException
    {
        return new WorkspaceDomainException($key, self::message($key, $parameters));
    }

    /** Only known command labels; never interpolate arbitrary child arguments. */
    public static function operation(array $command): string
    {
        if (($command[0] ?? null) === 'composer' && in_array($command[1] ?? null, ['require', 'update', 'remove', 'audit', 'run-script', 'config'], true)) {
            return 'composer '.$command[1];
        }
        if ($command === ['npm', 'ci'] || $command === ['npm', 'run', 'build']) {
            return implode(' ', $command);
        }
        if (($command[1] ?? null) === 'bin/console' && in_array($command[2] ?? null, [
            'symsvel:module:sync', 'symsvel:module:migrations:compile', 'symsvel:settings:sync',
            'symsvel:languages:translations:sync', 'doctrine:migrations:execute',
        ], true)) {
            return $command[2];
        }
        if (($command[1] ?? null) === 'scripts/symsvel-module-precache.php') {
            return 'symsvel-module-precache.php';
        }
        if (in_array($command[0] ?? null, ['sqlite3', 'pg_dump', 'pg_restore', 'mysqldump', 'mysql'], true)) {
            return $command[0];
        }
        return self::message('external_process');
    }

    public static function processFailure(array $command, ?int $exitCode, bool $database = false, ?\Throwable $previous = null): WorkspaceOperationException
    {
        return self::error($database ? 'database_process_failed' : 'process_failed', [
            '%operation%' => self::operation($command),
            '%code%' => $exitCode === null ? self::message('unknown_exit') : (string) $exitCode,
        ], $previous);
    }

    /** Common credential forms, not a general log sanitizer. */
    public static function detail(string $message): string
    {
        $message = preg_replace('~[a-z][a-z0-9+.-]*://[^\s\x00-\x1f]+~i', '[REDACTED]', $message) ?? '[REDACTED]';
        return preg_replace('~(?i)(password|passphrase|token|secret|api[_-]?key|DATABASE_URL|PGPASSWORD|MYSQL_PWD)\s*[:=]\s*(?:"[^"]*"|\x27[^\x27]*\x27|[^\s;,]+)~', '$1=[REDACTED]', $message) ?? '[REDACTED]';
    }

    public static function reason(\Throwable $error): ?string
    {
        return match (true) {
            $error instanceof WorkspaceOperationException, $error instanceof WorkspaceArgumentException, $error instanceof WorkspaceDomainException => $error->reason,
            $error instanceof WorkspaceTransactionLockException => 'lock.'.$error->reason,
            $error instanceof WorkspaceRecoveryRequired => 'recovery_required',
            default => null,
        };
    }

    public static function format(\Throwable $error): string
    {
        $reason = self::reason($error);
        return ($reason === null ? '' : '['.$reason.'] ').self::detail($error->getMessage());
    }
}
