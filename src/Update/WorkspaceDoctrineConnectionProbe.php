<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Update;

use SymSvel\Tooling\Process\PhpCliExecutableResolver;
use Symfony\Component\Process\Process;

/**
 * Inspect the project's own Runtime and Doctrine connection in an isolated
 * PHP process. Do not boot or retain a kernel in the transaction orchestrator.
 */
final class WorkspaceDoctrineConnectionProbe
{
    public function required(string $backend, bool $configured): bool
    {
        return $configured || file_exists($backend.'/src/Kernel.php') || is_link($backend.'/src/Kernel.php')
            || file_exists($backend.'/bin/console') || is_link($backend.'/bin/console');
    }

    public function assertMatches(string $backend, WorkspaceDatabaseTarget $target, bool $configured, bool $readIdentity = false): ?array
    {
        if (!$this->required($backend, $configured)) {
            // Standalone Composer fixtures have no Symfony application.
            return null;
        }

        $runtime = $backend.'/vendor/autoload_runtime.php';
        if (!is_file($runtime) || is_link($runtime)) {
            throw WorkspaceDatabaseEnvironment::error('doctrine_probe_failed');
        }

        // Use the generated Runtime entry point, including its exact options
        // and Dotenv loading. No credentials in the script or argv.
        $source = <<<'PHP'
<?php
$backend = $_SERVER['argv'][1];
$readIdentity = ($_SERVER['argv'][2] ?? '') === 'identity';
require_once $backend.'/vendor/autoload_runtime.php';

return static function (array $context) use ($backend, $readIdentity): \Closure {
    return static function () use ($context, $backend, $readIdentity): int {
        ob_start();
        try {
            if (($context['APP_ENV'] ?? null) !== 'dev'
                || ($context['DATABASE_URL'] ?? null) !== getenv('DATABASE_URL')) {
                return 1;
            }
            $kernel = new \App\Kernel($context['APP_ENV'], (bool) ($context['APP_DEBUG'] ?? false));
            if (realpath($kernel->getProjectDir()) !== realpath($backend)) {
                return 1;
            }
            try {
                $kernel->boot();
                $registry = $kernel->getContainer()->get('doctrine');
                if (count($registry->getConnectionNames()) !== 1) {
                    return 1;
                }
                $connection = $registry->getConnection();
                if (get_class($connection) !== \Doctrine\DBAL\Connection::class) {
                    return 1;
                }
                $params = $connection->getParams();
                $identity = null;
                if ($readIdentity && in_array($params['driver'] ?? null, ['pdo_pgsql', 'pdo_mysql'], true)) {
                    // This is a read-only query on the actual Doctrine connection.
                    $driver = $params['driver'];
                    $query = $driver === 'pdo_pgsql'
                        ? "SELECT json_build_array(current_database(), COALESCE(inet_server_addr()::text, ''), COALESCE(inet_server_port(), 0), EXTRACT(EPOCH FROM pg_postmaster_start_time())::text)::text"
                        : 'SELECT JSON_ARRAY(DATABASE(), @@hostname, @@port, @@server_id, @@version)';
                    $identity = $connection->fetchOne($query);
                    $connection->close();
                }
                $result = json_encode(['params' => $params, 'identity' => $identity], JSON_THROW_ON_ERROR);
            } finally {
                $kernel->shutdown();
            }
        } catch (\Throwable) {
            return 1;
        } finally {
            ob_end_clean();
        }
        echo $result;
        return 0;
    };
};
PHP;
        $file = @tempnam(sys_get_temp_dir(), 'symsvel-dbal-');
        if ($file === false) {
            throw WorkspaceDatabaseEnvironment::error('doctrine_probe_failed');
        }
        try {
            try {
                if (file_put_contents($file, $source) !== strlen($source)) {
                    throw new \RuntimeException();
                }
                $process = new Process([PhpCliExecutableResolver::resolve(), $file, $backend, $readIdentity ? 'identity' : 'parameters'], $backend, $target->childEnvironment());
                $process->setTimeout(90);
                $process->run();
                if (!$process->isSuccessful()) {
                    throw new \RuntimeException();
                }
                $result = json_decode($process->getOutput(), true, 32, JSON_THROW_ON_ERROR);
                if (!is_array($result) || !is_array($result['params'] ?? null)
                    || !array_key_exists('identity', $result)
                    || ($result['identity'] !== null && !is_string($result['identity']))) {
                    throw new \RuntimeException();
                }
            } catch (\Throwable) {
                // Kernel boot, Runtime and DBAL errors may include credentials.
                // Never attach their private process output or exception.
                throw WorkspaceDatabaseEnvironment::error('doctrine_probe_failed');
            }
            $target->assertConnectionParameters($result['params']);
            if ($readIdentity && in_array($result['params']['driver'] ?? null, ['pdo_pgsql', 'pdo_mysql'], true)) {
                return WorkspaceSqlIdentity::decode($result['identity'] ?? '');
            }
            return null;
        } finally {
            @unlink($file);
        }
    }
}
