<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Installation;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use SymSvel\Tooling\Installation\DocumentStorageProvisioner;

final class DocumentStorageProvisionerTest extends TestCase
{
    private string $workspace;

    protected function setUp(): void
    {
        $this->workspace = sys_get_temp_dir().'/symsvel-storage-provision-'.bin2hex(random_bytes(12));
        mkdir($this->workspace, 0700);
        mkdir($this->workspace.'/backend', 0700);
    }

    protected function tearDown(): void
    {
        // Use the existing cross-platform Symfony cleanup primitive: a Windows
        // directory symlink requires different removal semantics from POSIX.
        (new Filesystem())->remove($this->workspace);
    }

    public function testPreparesEnvironmentForBothPublicUrlModes(): void
    {
        $provisioner = new DocumentStorageProvisioner();
        $root = str_replace(DIRECTORY_SEPARATOR, '/', realpath($this->workspace).DIRECTORY_SEPARATOR.'storage');

        self::assertSame([
            'STORAGE_ROOT' => $root,
            'STORAGE_PUBLIC_URL' => '',
        ], $provisioner->prepareEnvironment($this->workspace.'/backend', '', false));
        file_put_contents($root.'/private/existing.txt', 'preserved');
        self::assertSame([
            'STORAGE_ROOT' => $root,
            'STORAGE_PUBLIC_URL' => 'https://cdn.example.test/files',
        ], $provisioner->prepareEnvironment($this->workspace.'/backend', ' https://cdn.example.test/files/ ', true));
        self::assertSame('preserved', file_get_contents($root.'/private/existing.txt'));
        self::assertSame('http://localhost:8080', $provisioner->prepareEnvironment($this->workspace.'/backend', 'http://localhost:8080', false)['STORAGE_PUBLIC_URL']);
        self::assertSame('', $provisioner->prepareEnvironment($this->workspace.'/backend', '', true)['STORAGE_PUBLIC_URL']);
    }

    public function testEffectiveVolumeProbeLeavesNoArtifactsOrExistingChanges(): void
    {
        $provisioner = new DocumentStorageProvisioner();
        $root = $provisioner->provision($this->workspace.'/backend')['root'];
        file_put_contents($root.'/private/existing.txt', 'private bytes');
        file_put_contents($root.'/public/existing.txt', 'public bytes');
        file_put_contents($root.'/system/existing.txt', 'internal bytes');
        $before = [];
        foreach (['public', 'private', 'system'] as $space) {
            $before[$space] = fileperms($root.'/'.$space) & 0777;
        }
        $provisioner->prepareEnvironment($this->workspace.'/backend', '', false);
        $provisioner->prepareEnvironment($this->workspace.'/backend', '', true);
        self::assertSame(['.', '..', 'private', 'public', 'system'], scandir($root));
        foreach (['public', 'private', 'system'] as $space) {
            self::assertSame(['.', '..', 'existing.txt'], scandir($root.'/'.$space));
            self::assertSame($before[$space], fileperms($root.'/'.$space) & 0777);
        }
        self::assertSame('private bytes', file_get_contents($root.'/private/existing.txt'));
        self::assertSame('public bytes', file_get_contents($root.'/public/existing.txt'));
        self::assertSame('internal bytes', file_get_contents($root.'/system/existing.txt'));
    }

    public function testReadOnlyProtectedDirectoryFailsWithoutLeavingProbeArtifacts(): void
    {
        if ('Windows' === PHP_OS_FAMILY) {
            self::markTestSkipped('POSIX mode test; NTFS ACL qualification is separate.');
        }
        $provisioner = new DocumentStorageProvisioner();
        $root = $provisioner->provision($this->workspace.'/backend')['root'];
        chmod($root.'/private', 0500);
        clearstatcache(true, $root.'/private');
        try {
            if (is_writable($root.'/private')) {
                self::markTestSkipped('Runner can bypass directory mode restrictions.');
            }
            try {
                $provisioner->prepareEnvironment($this->workspace.'/backend', '', false);
                self::fail('Expected effective volume probe failure.');
            } catch (\RuntimeException $exception) {
                self::assertSame('documents.provision.probe_failed', $exception->getMessage());
            }
            self::assertSame(['.', '..', 'private', 'public', 'system'], scandir($root));
            foreach (['public', 'private', 'system'] as $space) {
                self::assertSame(['.', '..'], scandir($root.'/'.$space));
            }
        } finally {
            chmod($root.'/private', 0700);
        }
    }

    public function testRecoveryQualifiesOnlyExistingNativeStorage(): void
    {
        $provisioner = new DocumentStorageProvisioner();
        $expected = realpath($this->workspace).DIRECTORY_SEPARATOR.'storage';
        try {
            $provisioner->qualifyExisting($this->workspace.'/backend', $expected);
            self::fail('Recovery must not provision missing storage.');
        } catch (\RuntimeException $exception) {
            self::assertSame('documents.recovery.volume_unavailable', $exception->getMessage());
        }
        self::assertDirectoryDoesNotExist($expected);

        $root = $provisioner->provision($this->workspace.'/backend')['root'];
        file_put_contents($root.'/private/keep.txt', 'keep');
        self::assertSame($root, $provisioner->qualifyExisting($this->workspace.'/backend', str_replace(DIRECTORY_SEPARATOR, '/', $root)));
        self::assertSame(['.', '..', 'private', 'public', 'system'], scandir($root));
        self::assertSame(['.', '..', 'keep.txt'], scandir($root.'/private'));

        rmdir($root.'/system');
        mkdir($this->workspace.'/other', 0700);
        foreach ([$root, $this->workspace.'/other'] as $invalid) {
            try {
                $provisioner->qualifyExisting($this->workspace.'/backend', $invalid);
                self::fail('Expected existing volume qualification refusal.');
            } catch (\RuntimeException $exception) {
                self::assertSame('documents.recovery.volume_unavailable', $exception->getMessage());
            }
            self::assertDirectoryDoesNotExist($root.'/system');
            self::assertSame('keep', file_get_contents($root.'/private/keep.txt'));
            self::assertSame(['.', '..'], scandir($this->workspace.'/other'));
        }
    }

    public function testRejectsInvalidPublicUrlsBeforeCreatingAnyDirectories(): void
    {
        $provisioner = new DocumentStorageProvisioner();
        foreach ([
            ['http://cdn.example.test', true],
            ['//cdn.example.test', false],
            ['https://user:pass@cdn.example.test', false],
            ['https://cdn.example.test?query=x', false],
            ['https://cdn.example.test#fragment', false],
            ['https://cdn.example.test/a\\b', false],
            ['https://cdn.example.test/a'.chr(10).'b', false],
            ['https://cdn.example.test:0', false],
            ['file:///storage/public', false],
        ] as [$url, $production]) {
            try {
                $provisioner->prepareEnvironment($this->workspace.'/backend', $url, $production);
                self::fail('Expected invalid public URL rejection.');
            } catch (\InvalidArgumentException $exception) {
                self::assertSame('documents.provision.invalid_public_url', $exception->getMessage());
            }
            self::assertDirectoryDoesNotExist($this->workspace.'/storage');
        }
    }

    public function testRefusesUnsafePosixModeWithoutRepairOrProbeResidue(): void
    {
        if ('Windows' === PHP_OS_FAMILY) {
            self::markTestSkipped('POSIX mode check; NTFS qualification is separate.');
        }
        $provisioner = new DocumentStorageProvisioner();
        $root = $provisioner->provision($this->workspace.'/backend')['root'];
        file_put_contents($root.'/private/keep.txt', 'keep');
        foreach (['public' => 0775, 'private' => 0750, 'system' => 0702] as $space => $mode) {
            $directory = $root.'/'.$space;
            $original = fileperms($directory) & 0777;
            chmod($directory, $mode);
            clearstatcache(true, $directory);
            try {
                foreach ([
                    fn () => $provisioner->prepareEnvironment($this->workspace.'/backend', '', false),
                    fn () => $provisioner->qualifyExisting($this->workspace.'/backend', $root),
                ] as $qualify) {
                    try {
                        $qualify();
                        self::fail('Unsafe permission mask accepted.');
                    } catch (\RuntimeException $error) {
                        self::assertSame('documents.provision.unsafe_permissions', $error->getMessage());
                    }
                    clearstatcache(true, $directory);
                    self::assertSame($mode, fileperms($directory) & 0777);
                    self::assertSame(['.', '..', 'private', 'public', 'system'], scandir($root));
                    self::assertSame('keep', file_get_contents($root.'/private/keep.txt'));
                }
            } finally {
                chmod($directory, $original);
            }
        }
    }

    public function testLocalExpectedWriterCheckIsReadOnlyAndRejectsOtherOwner(): void
    {
        if ('Windows' === PHP_OS_FAMILY) {
            self::assertTrue(true);
            return;
        }
        $provisioner = new DocumentStorageProvisioner();
        $backend = $this->workspace.'/backend';
        $root = $provisioner->provision($backend)['root'];
        $uid = fileowner($root);
        self::assertIsInt($uid);
        file_put_contents($root.'/private/keep.txt', 'preserved');
        if ($uid > 0) {
            $provisioner->assertExpectedPosixWriter($backend, $uid);
        }
        try {
            $provisioner->assertExpectedPosixWriter($backend, $uid + 1);
            self::fail('A different HTTP owner must be refused.');
        } catch (\RuntimeException $error) {
            self::assertSame('documents.provision.identity_mismatch', $error->getMessage());
        }
        self::assertSame('preserved', file_get_contents($root.'/private/keep.txt'));
        self::assertSame(['.', '..', 'private', 'public', 'system'], scandir($root));
        if ($uid > 0) {
            chmod($root.'/private', 0500);
            try {
                $provisioner->assertExpectedPosixWriter($backend, $uid);
                self::fail('An owner without write access must be refused.');
            } catch (\RuntimeException $error) {
                self::assertSame('documents.provision.unsafe_permissions', $error->getMessage());
            } finally {
                chmod($root.'/private', 0700);
            }
        }
    }

    public function testEmptyHandoffRefusesExistingContentAndNeverChangesOwners(): void
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() <= 0) {
            self::assertTrue(true);
            return;
        }
        $provisioner = new DocumentStorageProvisioner();
        $backend = $this->workspace.'/backend';
        $paths = $provisioner->emptyLocalHandoffPaths($backend);
        self::assertCount(4, $paths);
        $root = $paths[3];
        self::assertSame([$root.'/public', $root.'/private', $root.'/system', $root], $paths);
        $uid = posix_geteuid();
        self::assertSame($root, $provisioner->prepareQualifiedLocalEnvironment($backend, '', $uid)['STORAGE_ROOT']);
        file_put_contents($root.'/private/keep.txt', 'preserved');
        try {
            $provisioner->emptyLocalHandoffPaths($backend);
            self::fail('Nonempty volume must never be transferred.');
        } catch (\RuntimeException $error) {
            self::assertSame('documents.provision.nonempty_handoff', $error->getMessage());
        }
        self::assertSame('preserved', file_get_contents($root.'/private/keep.txt'));
        foreach ($paths as $path) {
            self::assertSame($uid, fileowner($path));
        }
    }

    public function testSetupErrorCataloguesHaveExactKeyParity(): void
    {
        $directory = dirname(__DIR__, 2).'/translations';
        $expected = [
            'documents.provision.authorization_failed',
            'documents.provision.authorization_required',
            'documents.provision.create_failed',
            'documents.provision.identity_mismatch',
            'documents.provision.invalid_backend',
            'documents.provision.invalid_public_url',
            'documents.provision.local_setup_failed',
            'documents.provision.local_setup_incompatible',
            'documents.provision.local_setup_ready',
            'documents.provision.nonempty_handoff',
            'documents.provision.probe_cleanup_failed',
            'documents.provision.probe_failed',
            'documents.provision.reader_access_failed',
            'documents.provision.setup_required',
            'documents.provision.unsafe_path',
            'documents.provision.unsafe_permissions',
            'documents.provision.writer_probe_failed',
        ];
        foreach (['en', 'fr'] as $locale) {
            $source = (string) file_get_contents($directory.'/documents_provision.'.$locale.'.yaml');
            $normalized = str_replace("\r\n", "\n", $source);
            foreach ([$source, $normalized, str_replace("\n", "\r\n", $normalized)] as $checkout) {
                preg_match_all("/^(documents\\.provision\\.[a-z_]+): '[^'\\r\\n]+'\\r?$/m", $checkout, $matches);
                $keys = $matches[1];
                sort($keys);
                self::assertSame($expected, $keys);
            }
        }
    }

    public function testCreatesOnlySiblingAndPreservesExistingFilesAndModes(): void
    {
        $provisioner = new DocumentStorageProvisioner();
        $result = $provisioner->provision($this->workspace.'/backend');
        $root = realpath($this->workspace).DIRECTORY_SEPARATOR.'storage';
        self::assertSame($root, $result['root']);
        self::assertCount(4, $result['created']);
        self::assertDirectoryDoesNotExist($this->workspace.'/backend/storage');
        foreach (['public', 'private', 'system'] as $name) {
            self::assertDirectoryExists($root.'/'.$name);
        }
        file_put_contents($root.'/private/existing.pdf', 'existing bytes');
        $mode = fileperms($root.'/private') & 0777;
        self::assertSame(['root' => $root, 'created' => []], $provisioner->provision($this->workspace.'/backend'));
        self::assertSame('existing bytes', file_get_contents($root.'/private/existing.pdf'));
        self::assertSame($mode, fileperms($root.'/private') & 0777);
    }

    public function testCompletesPartialLayoutWithoutReplacingExistingDirectory(): void
    {
        mkdir($this->workspace.'/storage', 0700);
        mkdir($this->workspace.'/storage/private', 0700);
        $result = (new DocumentStorageProvisioner())->provision($this->workspace.'/backend');
        self::assertCount(2, $result['created']);
        self::assertDirectoryExists($this->workspace.'/storage/public');
        self::assertDirectoryExists($this->workspace.'/storage/system');
    }

    public function testRejectsExistingFileBeforeCreatingOtherDirectories(): void
    {
        mkdir($this->workspace.'/storage', 0700);
        file_put_contents($this->workspace.'/storage/private', 'untouched');
        try {
            (new DocumentStorageProvisioner())->provision($this->workspace.'/backend');
            self::fail('Expected unsafe path refusal.');
        } catch (\RuntimeException $error) {
            self::assertSame('documents.provision.unsafe_path', $error->getMessage());
        }
        self::assertSame('untouched', file_get_contents($this->workspace.'/storage/private'));
        self::assertDirectoryDoesNotExist($this->workspace.'/storage/public');
        self::assertDirectoryDoesNotExist($this->workspace.'/storage/system');
    }

    public function testRefusesStorageSymlinkWithoutTouchingTarget(): void
    {
        mkdir($this->workspace.'/other', 0700);
        file_put_contents($this->workspace.'/other/keep.txt', 'untouched');
        if (!@symlink($this->workspace.'/other', $this->workspace.'/storage')) {
            self::markTestSkipped('Symlinks not available on this runner.');
        }
        $this->expectExceptionMessage('documents.provision.unsafe_path');
        try {
            (new DocumentStorageProvisioner())->provision($this->workspace.'/backend');
        } finally {
            self::assertDirectoryDoesNotExist($this->workspace.'/other/public');
            (new Filesystem())->remove($this->workspace.'/storage');
            clearstatcache(true, $this->workspace.'/storage');
            self::assertFalse(is_link($this->workspace.'/storage'));
            self::assertDirectoryDoesNotExist($this->workspace.'/storage');
            self::assertSame('untouched', file_get_contents($this->workspace.'/other/keep.txt'));
        }
    }

    public function testRefusesNonBackendDirectory(): void
    {
        $this->expectExceptionMessage('documents.provision.invalid_backend');
        (new DocumentStorageProvisioner())->provision($this->workspace);
    }
}
