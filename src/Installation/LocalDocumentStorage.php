<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Installation;

/** Local CLI only. Never run project PHP as root or grant shared document write ACLs. */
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
        if (PHP_OS_FAMILY === 'Darwin') {
            $this->grantDarwinReader($backend, $uid, $sudo);
            $provisioner->assertExpectedPosixWriter($backend, $uid);
        }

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

    /** Native macOS ACLs are independent of POSIX permission bits.
     * Grant only the actual developer account read/metadata and directory search.
     * Files inherit read access at staging creation, before hard-link publication.
     */
    private function grantDarwinReader(string $backend, int $writerUid, string $sudo): void
    {
        $reader = posix_getpwuid(posix_geteuid());
        if ($reader === false || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_.-]*[$]?$/D', $reader['name'])) {
            throw new \RuntimeException('documents.provision.reader_access_failed');
        }
        $root = dirname($backend).'/storage';
        $paths = [$root, $root.'/public', $root.'/private', $root.'/system'];
        $principal = 'user:'.$reader['name'].' allow ';
        // The root also creates staging files. Inheritance on both kinds of
        // children is needed for deep directories and the eventual file inode.
        // Search is directory-only: never grant execution of uploaded files.
        foreach ([
            $principal.'read,readattr,readextattr,readsecurity,file_inherit,directory_inherit',
            $principal.'search,directory_inherit',
        ] as $entry) {
            $this->execute([$sudo, '-u', '#'.$writerUid, '--', '/bin/chmod', '+a', $entry, ...$paths],
                'documents.provision.reader_access_failed');
        }
        foreach ($paths as $path) {
            clearstatcache(true, $path);
            if (!is_readable($path) || is_writable($path) || @scandir($path) === false) {
                throw new \RuntimeException('documents.provision.reader_access_failed');
            }
        }
    }

    private function execute(array $command, string $failure): void
    {
        $process = proc_open($command, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
        if (!is_resource($process) || proc_close($process) !== 0) {
            throw new \RuntimeException($failure);
        }
    }
}
