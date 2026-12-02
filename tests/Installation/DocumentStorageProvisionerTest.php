<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Installation;

use PHPUnit\Framework\TestCase;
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
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->workspace, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            if ($entry->isLink() || !$entry->isDir()) {
                unlink($entry->getPathname());
            } else {
                rmdir($entry->getPathname());
            }
        }
        rmdir($this->workspace);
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
        if (!@symlink($this->workspace.'/other', $this->workspace.'/storage')) {
            self::markTestSkipped('Symlinks not available on this runner.');
        }
        $this->expectExceptionMessage('documents.provision.unsafe_path');
        try {
            (new DocumentStorageProvisioner())->provision($this->workspace.'/backend');
        } finally {
            self::assertDirectoryDoesNotExist($this->workspace.'/other/public');
        }
    }

    public function testRefusesNonBackendDirectory(): void
    {
        $this->expectExceptionMessage('documents.provision.invalid_backend');
        (new DocumentStorageProvisioner())->provision($this->workspace);
    }
}
