<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Installation;

/**
 * Internal CLI adapter for the existing Git delivery transport.
 *
 * Load this class and the state classes before replacing vendor. The transport
 * retains its preflight, exact-release checks and outer deployment lock.
 * No Composer/Symfony autoload in this supervisor; no HTTP entry point.
 */
final class GitProductionDelivery
{
    public function __construct(private readonly TechnicalMaintenanceState $maintenance = new TechnicalMaintenanceState())
    {
    }

    /** @param non-empty-list<string> $mutationCommand Trusted local transport command. */
    public function run(string $backend, string $revision, array $mutationCommand, string $runtimeUser = ''): void
    {
        if (PHP_SAPI !== 'cli' || preg_match('/^[a-f0-9]{40}$/D', $revision) !== 1
            || $mutationCommand === [] || in_array('', $mutationCommand, true)
            || ($runtimeUser !== '' && preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]*$/D', $runtimeUser) !== 1)
            || $runtimeUser === 'root' || $runtimeUser === '0') {
            throw new \InvalidArgumentException('Invalid native Git delivery arguments.');
        }
        $canonical = realpath($backend);
        if ($canonical === false || is_link($backend) || basename($canonical) !== 'backend'
            || !is_dir($canonical.'/.git') || is_link($canonical.'/.git')) {
            throw new \DomainException('Native Git delivery requires an existing backend checkout.');
        }
        $backend = $canonical;
        $workspace = dirname($backend);
        $lock = $workspace.'/.symsvel/maintenance-requests.lock';
        // Do not publish a marker on an old/unqualified installation. The
        // transport must additionally check the real HTTP gate before mutation.
        if (is_link($lock) || !is_file($lock) || !is_readable($lock)
            || !is_file($backend.'/src/Maintenance/TechnicalMaintenance.php')) {
            throw new \DomainException('Native HTTP gate is not initialized; qualify the installed Back first.');
        }

        $this->maintenance->deliver($workspace, $revision, function () use ($backend, $workspace, $revision, $mutationCommand, $runtimeUser): bool {
            $this->execute($backend, $mutationCommand, 'Production transport failed.');
            $this->assertRevision($backend, $revision);
            $this->maintenance->assertActiveRevision($workspace, $revision);

            // The verification command is fixed, not a caller-supplied success
            // callback. It boots the freshly installed runtime in a new PHP process.
            $verify = [PHP_BINARY, 'bin/console', 'symsvel:production:verify', '--env=prod', '--no-interaction', '--revision='.$revision];
            if ($runtimeUser !== '') {
                // Optional existing SSH split-account deployment configuration.
                // A same-account deployment requires neither sudo nor Bash.
                $verify = ['sudo', '-n', '-u', $runtimeUser, '--', ...$verify];
            }
            $this->execute($backend, $verify, 'Production readiness verification failed.');
            $this->assertRevision($backend, $revision);

            return true;
        });
    }

    /** @param non-empty-list<string> $command */
    private function execute(string $backend, array $command, string $failure): void
    {
        // Array invocation avoids shell interpolation, including on Windows.
        // Keep the supervisor alive until the synchronous child has exited.
        $process = @proc_open($command, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, $backend, null, ['bypass_shell' => true]);
        if (!is_resource($process) || proc_close($process) !== 0) {
            throw new \RuntimeException($failure);
        }
    }

    private function assertRevision(string $backend, string $revision): void
    {
        $process = @proc_open(['git', 'rev-parse', '--verify', 'HEAD'], [0 => STDIN, 1 => ['pipe', 'w'], 2 => STDERR], $pipes, $backend, null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            throw new \RuntimeException('Unable to verify delivered Git revision.');
        }
        $actual = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($process) !== 0 || !is_string($actual) || trim($actual) !== $revision) {
            throw new \RuntimeException('Delivered Git revision does not match maintenance.');
        }
    }
}
