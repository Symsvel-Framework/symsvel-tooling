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
        // Only fixed stage codes cross the process boundary on failure.
        $phase = 21;
        try {
            if (($context['APP_ENV'] ?? null) !== 'dev'
                || ($context['DATABASE_URL'] ?? null) !== getenv('DATABASE_URL')) {
                return $phase;
            }
            $phase = 22;
            $kernel = new \App\Kernel($context['APP_ENV'], (bool) ($context['APP_DEBUG'] ?? false));
            if (realpath($kernel->getProjectDir()) !== realpath($backend)) {
                return $phase;
            }
            try {
                $kernel->boot();
                $phase = 23;
                $registry = $kernel->getContainer()->get('doctrine');
                if (count($registry->getConnectionNames()) !== 1) {
                    return $phase;
                }
                $phase = 24;
                $connection = $registry->getConnection();
                if (get_class($connection) !== \Doctrine\DBAL\Connection::class) {
                    return $phase;
                }
                $params = $connection->getParams();
                $identity = null;
                if ($readIdentity && in_array($params['driver'] ?? null, ['pdo_pgsql', 'pdo_mysql'], true)) {
                    // This is a read-only query on the actual Doctrine connection.
                    $phase = 25;
                    try {
                        $identity = $connection->fetchOne(\SymSvel\Tooling\Update\WorkspaceSqlIdentity::query($params['driver']));
                    } catch (\Doctrine\DBAL\Exception\DriverException $failure) {
                        // Only a fixed classification, never raw SQLSTATE, exception
                        // text, DSN, query or driver output.
                        return match (substr((string) $failure->getSQLState(), 0, 2)) {
                            '08' => 28,
                            '28' => 29,
                            '42' => 30,
                            default => $phase,
                        };
                    } finally {
                        $connection->close();
                    }
                }
                $phase = 26;
                $result = json_encode(['params' => $params, 'identity' => $identity], JSON_THROW_ON_ERROR);
            } finally {
                try {
                    $kernel->shutdown();
                } catch (\Throwable) {
                    // A shutdown failure must not certify a successful probe.
                    return 27;
                }
            }
        } catch (\Throwable) {
            return $phase;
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
            } catch (\Throwable) {
                throw WorkspaceDatabaseEnvironment::error('doctrine_probe_failed');
            }
            if (!$process->isSuccessful()) {
                throw WorkspaceDatabaseEnvironment::error(match ($process->getExitCode()) {
                    21 => 'doctrine_probe_context_failed',
                    22 => 'doctrine_probe_kernel_failed',
                    23 => 'doctrine_probe_registry_failed',
                    24 => 'doctrine_probe_connection_failed',
                    25 => 'doctrine_probe_identity_failed',
                    26 => 'doctrine_probe_protocol_failed',
                    27 => 'doctrine_probe_shutdown_failed',
                    28 => 'doctrine_probe_transport_failed',
                    29 => 'doctrine_probe_auth_failed',
                    30 => 'doctrine_probe_query_failed',
                    default => 'doctrine_probe_failed',
                });
            }
            try {
                $result = json_decode($process->getOutput(), true, 32, JSON_THROW_ON_ERROR);
                if (!is_array($result) || !is_array($result['params'] ?? null)
                    || !array_key_exists('identity', $result)
                    || ($result['identity'] !== null && !is_string($result['identity']))) {
                    throw new \RuntimeException();
                }
            } catch (\Throwable) {
                // Kernel boot, Runtime and DBAL errors may include credentials.
                // Never attach their private process output or exception.
                throw WorkspaceDatabaseEnvironment::error('doctrine_probe_protocol_failed');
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
