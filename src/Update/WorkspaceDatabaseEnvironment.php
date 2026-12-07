<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Update;

use Composer\Autoload\ClassLoader;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Process\Process;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;
use SymSvel\Tooling\Process\PhpCliExecutableResolver;

/**
 * Resolve the environment in the same kind of fresh PHP process as bin/console.
 * Never mutate the caller's environment or emit credentials to its progress stream.
 *
 * This is the environment layer, not a proof of Doctrine's final connection.
 */
final class WorkspaceDatabaseEnvironment
{
    /** @return array{environment: string, url: ?string, explicit: bool} */
    public function resolve(string $backend): array
    {
        $source = (new \ReflectionClass(self::class))->getFileName();
        $autoload = null;
        foreach (ClassLoader::getRegisteredLoaders() as $directory => $loader) {
            $file = $loader->findFile(self::class);
            if ($file !== false && realpath($file) === realpath($source) && is_file($directory.'/autoload.php')) {
                $autoload = $directory.'/autoload.php';
                break;
            }
        }
        if ($autoload === null) {
            throw self::error('resolution_failed');
        }

        // Neither the URL nor its password is passed as a command argument.
        $script = <<<'PHP'
try {
    require $argv[1];
    // Dotenv files may contain arbitrary trusted project bootstrap logic.
    // Never mix its incidental output with the private result protocol.
    ob_start();
    $result = \SymSvel\Tooling\Update\WorkspaceDatabaseEnvironment::readEnvironment($argv[2]);
    ob_end_clean();
    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (\Throwable) {
    exit(1);
}
PHP;
        try {
            $process = new Process([PhpCliExecutableResolver::resolve(), '-r', $script, '--', $autoload, $backend], $backend);
            $process->setTimeout(30);
            $process->run();
            if (!$process->isSuccessful()) {
                throw self::error('resolution_failed');
            }
            $result = json_decode($process->getOutput(), true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($result) || !is_string($result['environment'] ?? null)
                || !array_key_exists('url', $result)
                || ($result['url'] !== null && !is_string($result['url']))
                || !is_bool($result['explicit'] ?? null)) {
                throw self::error('resolution_failed');
            }
            return $result;
        } catch (\Throwable) {
            // Dotenv syntax errors and process output can contain the raw URL.
            // Do not attach the original exception or output to user diagnostics.
            throw self::error('resolution_failed');
        }
    }

    /**
     * Internal subprocess entry point. Uses native Dotenv precedence including
     * the compiled environment, interpolation and real environment variables.
     * @return array{environment: string, url: ?string, explicit: bool}
     */
    public static function readEnvironment(string $backend): array
    {
        $base = $backend.'/.env';
        $dotenv = new Dotenv();
        $loaded = explode(',', (string) ($_SERVER['SYMFONY_DOTENV_VARS'] ?? $_ENV['SYMFONY_DOTENV_VARS'] ?? ''));
        $external = array_key_exists('DATABASE_URL', $_SERVER) || array_key_exists('DATABASE_URL', $_ENV);
        $external = $external && !in_array('DATABASE_URL', $loaded, true);

        // A base/example value alone never authorizes a database checkpoint.
        // Capture the baseline in a temporary superglobal scope before native
        // bootEnv loads all the actual layers.
        $server = $_SERVER;
        $env = $_ENV;
        $baseline = null;
        try {
            $baseFile = is_file($base) ? $base : $base.'.dist';
            if (is_file($baseFile)) {
                $dotenv->load($baseFile);
                $baseline = $_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? null;
            }
        } finally {
            $_SERVER = $server;
            $_ENV = $env;
        }

        if (is_file($base) || is_file($base.'.dist') || is_file($base.'.local.php')) {
            $dotenv->bootEnv($base);
        } elseif (is_file($base.'.local')) {
            // Standalone fixtures/legacy workspaces without a base .env.
            // A normal Back runtime always supplies the base file.
            $dotenv->load($base.'.local');
        }

        $environment = (string) ($_SERVER['APP_ENV'] ?? $_ENV['APP_ENV'] ?? 'dev');
        $url = $_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? null;
        if ($url !== null && !is_string($url)) {
            throw new \RuntimeException();
        }
        $explicit = $external || ($url !== null && $url !== $baseline);
        return ['environment' => $environment, 'url' => $url, 'explicit' => $explicit];
    }

    /**
     * Resolve an explicitly configured development database; never authorize
     * the example URL, and never perform a database transaction during bootstrap.
     * @param array{environment: string, url: ?string, explicit: bool} $effective
     */
    public function checkpointTarget(array $effective, bool $configured, bool $bootstrap, ?string $backend = null): ?WorkspaceDatabaseTarget
    {
        if ($bootstrap && $effective['explicit']) {
            throw self::error('checkpoint_mismatch');
        }
        if (!$effective['explicit']) {
            if ($configured) {
                throw self::error('checkpoint_mismatch');
            }
            return null;
        }
        if ($effective['environment'] !== 'dev') {
            throw self::error('environment_refused');
        }
        if ($effective['url'] === null || $effective['url'] === '') {
            throw self::error('checkpoint_mismatch');
        }
        return WorkspaceDatabaseTarget::fromUrl($effective['url'], $backend);
    }

    public static function message(string $key, string $locale): string
    {
        $locale = preg_match('/^fr(?:$|[_\-.@])/i', $locale) ? 'fr' : 'en';
        $translator = new Translator($locale);
        $translator->setFallbackLocales(['en']);
        $translator->addLoader('array', new ArrayLoader());
        foreach (['en', 'fr'] as $language) {
            $translator->addResource('array', require dirname(__DIR__, 2).'/translations/workspace_database.'.$language.'.php', $language);
        }
        return $translator->trans($key);
    }

    public static function error(string $key): \RuntimeException
    {
        $locale = getenv('LC_ALL') ?: (getenv('LC_MESSAGES') ?: (getenv('LANG') ?: 'en'));
        return new WorkspaceOperationException('database.'.$key, self::message($key, $locale));
    }
}
