<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Installation;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use SymSvel\Tooling\Installation\ProductionRuntimePermissions;

final class ProductionRuntimePermissionsTest extends TestCase
{
    public function testPreparationCreatesOnlyRuntimeRootsAndPreservesExistingData(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('Non-root deployment account required.');
        }
        $backend = sys_get_temp_dir().'/symsvel-production-runtime-'.bin2hex(random_bytes(8));
        $fs = new Filesystem();
        $fs->mkdir($backend.'/var');
        try {
            $fs->dumpFile($backend.'/var/database.sqlite', 'persistent');
            $runtime = new ProductionRuntimePermissions();
            $runtime->prepare($backend);
            foreach (['cache', 'log'] as $name) {
                self::assertDirectoryExists($backend.'/var/'.$name);
                self::assertSame([], iterator_to_array(new \FilesystemIterator($backend.'/var/'.$name)));
            }
            self::assertSame('persistent', file_get_contents($backend.'/var/database.sqlite'));
            $fs->dumpFile($backend.'/var/log/prod.log', 'diagnostic');
            $runtime->qualify($backend);
            self::assertSame('diagnostic', file_get_contents($backend.'/var/log/prod.log'));
            self::assertSame(['prod.log'], array_keys(iterator_to_array(new \FilesystemIterator($backend.'/var/log', \FilesystemIterator::KEY_AS_FILENAME | \FilesystemIterator::SKIP_DOTS))));
        } finally {
            $fs->remove($backend);
        }
    }

    public function testRedirectedRuntimeIsRefusedBeforeOtherRootIsCreated(): void
    {
        $root = sys_get_temp_dir().'/symsvel-production-link-'.bin2hex(random_bytes(8));
        $fs = new Filesystem();
        $fs->mkdir([$root.'/backend/var', $root.'/outside']);
        try {
            $fs->dumpFile($root.'/outside/retained', 'private');
            if (!@symlink($root.'/outside', $root.'/backend/var/log')) {
                self::markTestSkipped('Symlinks unavailable.');
            }
            try {
                (new ProductionRuntimePermissions())->prepare($root.'/backend');
                self::fail('Redirected runtime must be refused.');
            } catch (\RuntimeException $error) {
                self::assertSame('runtime_permissions.unsafe_path', $error->getMessage());
            }
            self::assertDirectoryDoesNotExist($root.'/backend/var/cache');
            self::assertSame('private', file_get_contents($root.'/outside/retained'));
        } finally {
            $fs->remove($root);
        }
    }

    public function testQualificationRefusesMissingRootsWithoutCreatingThem(): void
    {
        $backend = sys_get_temp_dir().'/symsvel-production-missing-'.bin2hex(random_bytes(8));
        mkdir($backend);
        try {
            (new ProductionRuntimePermissions())->qualify($backend);
            self::fail('Missing runtime must not pass qualification.');
        } catch (\RuntimeException $error) {
            self::assertSame('runtime_permissions.probe_failed', $error->getMessage());
            self::assertDirectoryDoesNotExist($backend.'/var');
        } finally {
            rmdir($backend);
        }
    }

    public function testTranslationsAreCompleteAndFallBackToEnglish(): void
    {
        $base = dirname(__DIR__, 2).'/translations/runtime_permissions.';
        $en = require $base.'en.php';
        $fr = require $base.'fr.php';
        self::assertSame(array_keys($en), array_keys($fr));
        foreach ($en as $key => $value) {
            self::assertSame($value, ProductionRuntimePermissions::text($key, 'en'));
            self::assertSame($value, ProductionRuntimePermissions::text($key, 'de'));
            self::assertSame($fr[$key], ProductionRuntimePermissions::text($key, 'fr'));
            self::assertNotSame($value, $fr[$key]);
        }
    }
}
