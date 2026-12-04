<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Installation;

/** Local CLI only. Never run project PHP as root or grant shared document ACLs. */
final class LocalDocumentStorage
{
    /** @param callable(string): void $notice */
    public function prepare(string $backend, int $uid, callable $notice): void
    {
        if (PHP_SAPI !== 'cli' || !in_array(PHP_OS_FAMILY, ['Darwin', 'Linux'], true)
            || !function_exists('posix_geteuid') || !function_exists('posix_getpwuid')
            || posix_geteuid() <= 0 || $uid <= 0 || posix_getpwuid($uid) === false
            || is_link($backend) || realpath($backend) !== $backend || basename($backend) !== 'backend') {
            throw new \RuntimeException('documents.provision.identity_mismatch');
        }
        if (!in_array((new SetupState())->read(dirname($backend)),
            [SetupState::PENDING, SetupState::RUNNING, SetupState::DATABASE_READY], true)) {
            throw new \RuntimeException('documents.provision.setup_required');
        }
        $provisioner = new DocumentStorageProvisioner();
        if ($uid === posix_geteuid()) {
            $provisioner->prepareEnvironment($backend, '', false);
            return;
        }

        $sudo = '/usr/bin/sudo';
        if (!is_executable($sudo)) {
            throw new \RuntimeException('documents.provision.authorization_failed');
        }
        $notice('documents.provision.authorization_required');
        try {
            $provisioner->assertExpectedPosixWriter($backend, $uid);
        } catch (\RuntimeException) {
            // Validate every directory and its emptiness before requesting any
            // privileged mutation. No -R, no shell, no arbitrary path arguments.
            $paths = $provisioner->emptyLocalHandoffPaths($backend);
            $chown = PHP_OS_FAMILY === 'Darwin' ? '/usr/sbin/chown' : '/usr/bin/chown';
            if (!is_executable($chown)) {
                throw new \RuntimeException('documents.provision.authorization_failed');
            }
            $this->execute([$sudo, '--', $chown, '-h', (string) $uid, ...$paths],
                'documents.provision.authorization_failed');
        }
        $provisioner->assertExpectedPosixWriter($backend, $uid);

        // Only the native provisioner is loaded by the non-root writer process.
        // No project Composer scripts, Symfony kernel or privileged PHP.
        $source = (new \ReflectionClass(DocumentStorageProvisioner::class))->getFileName();
        if (!is_string($source)) {
            throw new \RuntimeException('documents.provision.probe_failed');
        }
        $probe = <<<'PHP'
if (!function_exists('posix_geteuid') || posix_geteuid() !== (int) $argv[3]) {
    exit(1);
}
require $argv[1];
try {
    (new \SymSvel\Tooling\Installation\DocumentStorageProvisioner())
        ->qualifyExisting($argv[2], dirname($argv[2]).DIRECTORY_SEPARATOR.'storage');
} catch (\Throwable) {
    exit(1);
}
PHP;
        $this->execute([$sudo, '-u', '#'.$uid, '--', PHP_BINARY, '-r', $probe, $source, $backend, (string) $uid],
            'documents.provision.writer_probe_failed');
    }

    private function execute(array $command, string $failure): void
    {
        $process = proc_open($command, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
        if (!is_resource($process) || proc_close($process) !== 0) {
            throw new \RuntimeException($failure);
        }
    }
}
