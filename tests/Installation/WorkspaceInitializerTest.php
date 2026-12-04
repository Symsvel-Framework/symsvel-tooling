<?php
declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Installation;

use PHPUnit\Framework\TestCase;
use SymSvel\Tooling\Installation\WorkspaceInitializer;

final class WorkspaceInitializerTest extends TestCase
{
    public function testInitializationCreatesDocumentationAndSecretsWithoutOverwritingExistingFiles(): void
    {
        $root = sys_get_temp_dir().'/symsvel-workspace-'.bin2hex(random_bytes(6));
        mkdir($root);
        try {
            $initializer = new WorkspaceInitializer();
            $initializer->initialize($root);
            $locks = [];
            foreach (['maintenance-state.lock', 'maintenance-requests.lock'] as $name) {
                $path = $root.'/.symsvel/'.$name;
                self::assertFileExists($path);
                self::assertSame('', file_get_contents($path));
                clearstatcache(true, $path);
                if (PHP_OS_FAMILY !== 'Windows') {
                    self::assertSame(0644, fileperms($path) & 0777);
                }
                $locks[$path] = fileinode($path);
            }
            self::assertFileDoesNotExist($root.'/.symsvel/maintenance.json');
            self::assertDirectoryExists($root.'/dev-doc/docs');
            self::assertDirectoryExists($root.'/admin-doc/docs');
            self::assertDirectoryExists($root.'/user-doc/docs');
            self::assertFileExists($root.'/admin-doc/docs/index.md');
            self::assertFileExists($root.'/user-doc/docs/index.md');
            self::assertFileDoesNotExist($root.'/admin-doc/site/index.html');
            self::assertFileDoesNotExist($root.'/user-doc/site/index.html');
            self::assertFileDoesNotExist($root.'/dev-doc/site/index.html');
            self::assertDirectoryDoesNotExist($root.'/dev-doc/.venv');
            self::assertFileExists($root.'/dev-doc/mkdocs.yml');
            self::assertStringContainsString('name: material', (string) file_get_contents($root.'/dev-doc/mkdocs.yml'));
            self::assertStringContainsString('mkdocs-material', (string) file_get_contents($root.'/dev-doc/requirements.txt'));
            self::assertFileExists($root.'/secrets/.env.example');
            $tokenPath = $root.'/.symsvel/setup-token';
            self::assertFileExists($tokenPath);
            clearstatcache(true, $tokenPath);
            self::assertSame(0600, fileperms($tokenPath) & 0777);
            $token = file_get_contents($tokenPath);
            self::assertMatchesRegularExpression('/^[a-f0-9]{64}\\n$/', $token);
            file_put_contents($root.'/secrets/.env.example', 'CUSTOM=1');
            file_put_contents($root.'/admin-doc/docs/index.md', '# Personnalisation');
            $initializer->initialize($root);
            self::assertSame('CUSTOM=1', file_get_contents($root.'/secrets/.env.example'));
            self::assertSame('# Personnalisation', file_get_contents($root.'/admin-doc/docs/index.md'));
            self::assertStringContainsString('/site/', (string) file_get_contents($root.'/user-doc/.gitignore'));
            self::assertSame($token, file_get_contents($tokenPath));
            foreach ($locks as $path => $inode) {
                clearstatcache(true, $path);
                self::assertSame($inode, fileinode($path));
                self::assertSame('', file_get_contents($path));
            }
        } finally {
            (new \Symfony\Component\Process\Process(['rm', '-rf', '--', $root]))->run();
        }
    }

    public function testUnsafeExistingLockIsRefusedBeforeOtherLockIsCreated(): void
    {
        $root = sys_get_temp_dir().'/symsvel-locks-'.bin2hex(random_bytes(6));
        mkdir($root.'/.symsvel/maintenance-requests.lock', 0777, true);
        try {
            (new WorkspaceInitializer())->initialize($root);
            self::fail('Unsafe existing lock must be refused.');
        } catch (\RuntimeException $error) {
            self::assertSame('documents.recovery.request_lock_unsafe', $error->getMessage());
            self::assertDirectoryExists($root.'/.symsvel/maintenance-requests.lock');
            self::assertFileDoesNotExist($root.'/.symsvel/maintenance-state.lock');
        } finally {
            unlink($root.'/.symsvel/setup.json');
            rmdir($root.'/.symsvel/maintenance-requests.lock');
            rmdir($root.'/.symsvel');
            rmdir($root);
        }
    }
}
