<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Composer;

use PHPUnit\Framework\TestCase;
use SymSvel\Tooling\Composer\WorkspaceFileSnapshot;

final class WorkspaceFileSnapshotTest extends TestCase
{
    public function testRollbackKeepsRuntimeRootsAndLogsButInvalidatesCompiledCache(): void
    {
        $root = sys_get_temp_dir().'/symsvel-runtime-roots-'.bin2hex(random_bytes(8));
        $backend = $root.'/backend';
        $transaction = $root.'/checkpoint';
        $filesystem = new \Symfony\Component\Filesystem\Filesystem();
        try {
            $filesystem->mkdir([$backend.'/var/cache/dev', $backend.'/var/log', $transaction]);
            $filesystem->dumpFile($backend.'/var/cache/dev/container.php', 'old cache');
            $filesystem->dumpFile($backend.'/var/log/dev.log', 'before');
            $filesystem->dumpFile($backend.'/var/data.txt', 'original');
            $snapshot = new WorkspaceFileSnapshot($backend, $transaction, ['backend']);
            $before = [stat($backend.'/var/cache'), stat($backend.'/var/log')];
            $snapshot->capture();
            self::assertDirectoryDoesNotExist($transaction.'/workspace/backend/var/cache');
            self::assertDirectoryDoesNotExist($transaction.'/workspace/backend/var/log');
            $filesystem->dumpFile($backend.'/var/cache/dev/container.php', 'failed cache');
            $filesystem->dumpFile($backend.'/var/cache/.stale', 'hidden');
            file_put_contents($backend.'/var/log/dev.log', ' after', FILE_APPEND);
            $filesystem->dumpFile($backend.'/var/data.txt', 'changed');
            $snapshot->restore();
            self::assertSame('original', file_get_contents($backend.'/var/data.txt'));
            self::assertSame('before after', file_get_contents($backend.'/var/log/dev.log'));
            self::assertSame([], iterator_to_array(new \FilesystemIterator($backend.'/var/cache')));
            foreach (['cache', 'log'] as $index => $name) {
                $path = $backend.'/var/'.$name;
                clearstatcache(true, $path);
                $after = stat($path);
                foreach (['dev', 'ino', 'uid', 'gid', 'mode'] as $attribute) {
                    self::assertSame($before[$index][$attribute], $after[$attribute]);
                }
            }
        } finally {
            $filesystem->remove($root);
        }
    }

    public function testRollbackPreservesRuntimeRootsCreatedAfterCapture(): void
    {
        $root = sys_get_temp_dir().'/symsvel-new-runtime-roots-'.bin2hex(random_bytes(8));
        $backend = $root.'/backend';
        $transaction = $root.'/checkpoint';
        $filesystem = new \Symfony\Component\Filesystem\Filesystem();
        try {
            $filesystem->mkdir([$backend, $transaction]);
            $snapshot = new WorkspaceFileSnapshot($backend, $transaction, ['backend']);
            $snapshot->capture();
            $filesystem->dumpFile($backend.'/var/cache/dev/stale.php', 'generated');
            $filesystem->dumpFile($backend.'/var/log/dev.log', 'diagnostic');
            $snapshot->restore();
            self::assertDirectoryExists($backend.'/var/cache');
            self::assertSame([], iterator_to_array(new \FilesystemIterator($backend.'/var/cache')));
            self::assertSame('diagnostic', file_get_contents($backend.'/var/log/dev.log'));
        } finally {
            $filesystem->remove($root);
        }
    }

    public function testScopedSnapshotRestoresOnlySelectedComponent(): void
    {
        $root = sys_get_temp_dir().'/symsvel-snapshot-scope-'.bin2hex(random_bytes(8));
        $backend = $root.'/backend';
        $transaction = $backend.'/.symsvel/transactions/test';
        mkdir($transaction, 0700, true);
        mkdir($root.'/app');
        mkdir($root.'/bo');
        file_put_contents($backend.'/source.php', 'backend-original');
        file_put_contents($root.'/app/page.svelte', 'app-original');
        file_put_contents($root.'/bo/page.svelte', 'bo-original');
        $snapshot = new WorkspaceFileSnapshot($backend, $transaction, ['app']);
        try {
            $snapshot->capture();
            file_put_contents($backend.'/source.php', 'backend-changed');
            file_put_contents($root.'/app/page.svelte', 'app-changed');
            file_put_contents($root.'/bo/page.svelte', 'bo-changed');
            file_put_contents($root.'/app/new.svelte', 'new');
            $snapshot->restore();
            self::assertSame('app-original', file_get_contents($root.'/app/page.svelte'));
            self::assertFileDoesNotExist($root.'/app/new.svelte');
            self::assertSame('backend-changed', file_get_contents($backend.'/source.php'));
            self::assertSame('bo-changed', file_get_contents($root.'/bo/page.svelte'));
        } finally {
            $snapshot->discard();
            foreach ([$backend.'/source.php', $root.'/app/page.svelte', $root.'/app/new.svelte', $root.'/bo/page.svelte'] as $file) {
                @unlink($file);
            }
            @rmdir($root.'/app');
            @rmdir($root.'/bo');
            @rmdir($transaction);
            @rmdir(dirname($transaction));
            @rmdir(dirname(dirname($transaction)));
            @rmdir($backend);
            @rmdir($root);
        }
    }

    public function testScopedSnapshotRejectsUnknownComponent(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new WorkspaceFileSnapshot('/tmp/backend', '/tmp/checkpoint', ['../outside']);
    }

    public function testCorruptedSourceCheckpointDoesNotDeleteNewWorkspaceFiles(): void
    {
        $root = sys_get_temp_dir().'/symsvel-snapshot-corrupt-'.bin2hex(random_bytes(8));
        $backend = $root.'/backend';
        $transaction = $backend.'/.symsvel/transactions/test';
        mkdir($transaction, 0700, true);
        file_put_contents($backend.'/source.php', 'original');
        $snapshot = new WorkspaceFileSnapshot($backend, $transaction);
        try {
            $snapshot->capture();
            file_put_contents($backend.'/source.php', 'mutated');
            file_put_contents($backend.'/new.php', 'new file');
            file_put_contents($transaction.'/workspace/backend/source.php', 'corrupted');
            try {
                $snapshot->restore();
                self::fail('Corrupted source checkpoint must abort before any deletion.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('altered backup for backend/source.php', $error->getMessage());
                self::assertSame('mutated', file_get_contents($backend.'/source.php'));
                self::assertSame('new file', file_get_contents($backend.'/new.php'));
            }
        } finally {
            $snapshot->discard();
            @unlink($backend.'/source.php');
            @unlink($backend.'/new.php');
            @rmdir($transaction);
            @rmdir(dirname($transaction));
            @rmdir(dirname(dirname($transaction)));
            @rmdir($backend);
            @rmdir($root);
        }
    }

    public function testMissingSourceCheckpointDoesNotDeleteNewWorkspaceFiles(): void
    {
        $root = sys_get_temp_dir().'/symsvel-snapshot-missing-'.bin2hex(random_bytes(8));
        $backend = $root.'/backend';
        $transaction = $backend.'/.symsvel/transactions/test';
        mkdir($transaction, 0700, true);
        file_put_contents($backend.'/source.php', 'original');
        $snapshot = new WorkspaceFileSnapshot($backend, $transaction);
        try {
            $snapshot->capture();
            file_put_contents($backend.'/source.php', 'mutated');
            file_put_contents($backend.'/new.php', 'new file');
            unlink($transaction.'/workspace/backend/source.php');
            try {
                $snapshot->restore();
                self::fail('Missing source checkpoint must abort before any deletion.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('altered backup for backend/source.php', $error->getMessage());
                self::assertSame('mutated', file_get_contents($backend.'/source.php'));
                self::assertSame('new file', file_get_contents($backend.'/new.php'));
            }
        } finally {
            $snapshot->discard();
            @unlink($backend.'/source.php');
            @unlink($backend.'/new.php');
            @rmdir($transaction);
            @rmdir(dirname($transaction));
            @rmdir(dirname(dirname($transaction)));
            @rmdir($backend);
            @rmdir($root);
        }
    }

    public function testRollbackRejectsReplacedComponentRootWithoutTouchingExternalFiles(): void
    {
        $root = sys_get_temp_dir().'/symsvel-snapshot-replaced-root-'.bin2hex(random_bytes(8));
        $backend = $root.'/backend';
        $bo = $root.'/bo';
        $outside = $root.'/outside';
        $transaction = $backend.'/.symsvel/transactions/test';
        mkdir($transaction, 0700, true);
        mkdir($bo);
        mkdir($outside);
        file_put_contents($bo.'/component.js', 'original');
        file_put_contents($outside.'/component.js', 'external');
        $snapshot = new WorkspaceFileSnapshot($backend, $transaction);
        try {
            $snapshot->capture();
            unlink($bo.'/component.js');
            rmdir($bo);
            symlink($outside, $bo);
            try {
                $snapshot->restore();
                self::fail('Replaced component root must block rollback.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('missing or symlinked component', $error->getMessage());
                self::assertSame('external', file_get_contents($outside.'/component.js'));
            }
        } finally {
            $snapshot->discard();
            @unlink($bo);
            @unlink($outside.'/component.js');
            @rmdir($outside);
            @rmdir($transaction);
            @rmdir(dirname($transaction));
            @rmdir(dirname(dirname($transaction)));
            @rmdir($backend);
            @rmdir($root);
        }
    }

    public function testCaptureRejectsSymlinkedComponentRoot(): void
    {
        $root = sys_get_temp_dir().'/symsvel-snapshot-root-'.bin2hex(random_bytes(8));
        $backend = $root.'/backend';
        $transaction = $backend.'/.symsvel/transactions/test';
        mkdir($transaction, 0700, true);
        mkdir($root.'/external');
        symlink($root.'/external', $root.'/bo');
        $snapshot = new WorkspaceFileSnapshot($backend, $transaction);
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('untrusted symlinked component');
            $snapshot->capture();
        } finally {
            @unlink($root.'/bo');
            @rmdir($root.'/external');
            @rmdir($transaction);
            @rmdir(dirname($transaction));
            @rmdir(dirname(dirname($transaction)));
            @rmdir($backend);
            @rmdir($root);
        }
    }

    public function testRejectsRedirectedCheckpointDirectoryBeforeChangingWorkspace(): void
    {
        $root = sys_get_temp_dir().'/symsvel-snapshot-checkpoint-link-'.bin2hex(random_bytes(8));
        $backend = $root.'/backend';
        $transaction = $backend.'/.symsvel/transactions/test';
        mkdir($transaction, 0700, true);
        file_put_contents($backend.'/source.php', 'original');
        $snapshot = new WorkspaceFileSnapshot($backend, $transaction);
        try {
            $snapshot->capture();
            file_put_contents($backend.'/source.php', 'changed');
            file_put_contents($backend.'/new.php', 'keep');
            rename($transaction.'/workspace/backend', $transaction.'/saved-backend');
            symlink($transaction.'/saved-backend', $transaction.'/workspace/backend');
            try {
                $snapshot->restore();
                self::fail('Redirected checkpoint directory must be rejected.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('symlinked backup directory', $error->getMessage());
                self::assertSame('changed', file_get_contents($backend.'/source.php'));
                self::assertSame('keep', file_get_contents($backend.'/new.php'));
            }
        } finally {
            @unlink($transaction.'/workspace/backend');
            @rename($transaction.'/saved-backend', $transaction.'/workspace/backend');
            $snapshot->discard();
            @unlink($backend.'/source.php');
            @unlink($backend.'/new.php');
            @rmdir($transaction);
            @rmdir(dirname($transaction));
            @rmdir(dirname(dirname($transaction)));
            @rmdir($backend);
            @rmdir($root);
        }
    }

    public function testRestorePreservesExecutablePermissions(): void
    {
        $root = sys_get_temp_dir().'/symsvel-snapshot-mode-'.bin2hex(random_bytes(8));
        $backend = $root.'/backend';
        $transaction = $backend.'/.symsvel/transactions/test';
        mkdir($transaction, 0700, true);
        $script = $backend.'/deploy.sh';
        file_put_contents($script, '#!/bin/sh');
        chmod($script, 0755);
        $snapshot = new WorkspaceFileSnapshot($backend, $transaction);
        try {
            $snapshot->capture();
            chmod($script, 0644);
            file_put_contents($script, 'broken');
            $snapshot->restore();
            self::assertSame('#!/bin/sh', file_get_contents($script));
            self::assertSame(0755, fileperms($script) & 0777);
        } finally {
            $snapshot->discard();
            @unlink($script);
            @rmdir($transaction);
            @rmdir(dirname($transaction));
            @rmdir(dirname(dirname($transaction)));
            @rmdir($backend);
            @rmdir($root);
        }
    }

    public function testCaptureFailureCannotProduceAUsableSnapshot(): void
    {
        $root = sys_get_temp_dir().'/symsvel-snapshot-capture-'.bin2hex(random_bytes(8));
        $backend = $root.'/backend';
        $transaction = $backend.'/.symsvel/transactions/test';
        mkdir($transaction, 0700, true);
        file_put_contents($backend.'/source.txt', 'must remain untouched');
        // Simulate an inaccessible snapshot destination without relying on chmod
        // (which behaves differently when tests run as root).
        file_put_contents($transaction.'/workspace', 'blocked');
        $snapshot = new WorkspaceFileSnapshot($backend, $transaction);
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Unable to prepare snapshot');
            $snapshot->capture();
        } finally {
            self::assertSame('must remain untouched', file_get_contents($backend.'/source.txt'));
            unlink($transaction.'/workspace');
            unlink($backend.'/source.txt');
            rmdir($transaction);
            rmdir(dirname($transaction));
            rmdir(dirname(dirname($transaction)));
            rmdir($backend);
            rmdir($root);
        }
    }

    public function testRollbackDoesNotFollowSymlinkIntoExternalDirectory(): void
    {
        $root = sys_get_temp_dir().'/symsvel-snapshot-symlink-'.bin2hex(random_bytes(8));
        $backend = $root.'/backend';
        $bo = $root.'/bo';
        $outside = $root.'/outside';
        $transaction = $backend.'/.symsvel/transactions/test';
        mkdir($transaction, 0700, true);
        mkdir($bo.'/src', 0775, true);
        mkdir($outside);
        file_put_contents($bo.'/src/component.js', 'original');
        file_put_contents($outside.'/component.js', 'external');
        $snapshot = new WorkspaceFileSnapshot($backend, $transaction);
        try {
            $snapshot->capture();
            unlink($bo.'/src/component.js');
            rmdir($bo.'/src');
            symlink($outside, $bo.'/src');
            $snapshot->restore();
            self::assertSame('original', file_get_contents($bo.'/src/component.js'));
            self::assertSame('external', file_get_contents($outside.'/component.js'));
            self::assertFalse(is_link($bo.'/src'));
        } finally {
            $snapshot->discard();
            @unlink($bo.'/src/component.js');
            @unlink($bo.'/src');
            @rmdir($bo.'/src');
            @unlink($outside.'/component.js');
            @rmdir($outside);
            @rmdir($bo);
            @rmdir($transaction);
            @rmdir(dirname($transaction));
            @rmdir(dirname(dirname($transaction)));
            @rmdir($backend);
            @rmdir($root);
        }
    }
}
