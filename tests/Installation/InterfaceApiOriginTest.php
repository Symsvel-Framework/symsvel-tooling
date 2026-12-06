<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Installation;

use PHPUnit\Framework\TestCase;
use SymSvel\Tooling\Installation\InterfaceApiOrigin;

final class InterfaceApiOriginTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/symsvel-api-origin-'.bin2hex(random_bytes(8));
        mkdir($this->root);
        foreach (['backend', 'bo', 'app', 'front'] as $scope) {
            mkdir($this->root.'/'.$scope);
        }
    }

    protected function tearDown(): void
    {
        foreach (['backend', 'bo', 'app', 'front'] as $scope) {
            $path = $this->root.'/'.$scope.'/.env.local';
            if (is_file($path) || is_link($path)) {
                unlink($path);
            }
            rmdir($this->root.'/'.$scope);
        }
        rmdir($this->root);
    }

    public function testPublishesOnlyTheConfiguredOriginForAllInterfaces(): void
    {
        $backend = $this->root.'/backend';
        file_put_contents($backend.'/.env.local', "APP_SECRET=private-value\nSYMSVEL_BACK_ORIGIN=\"http://api.choralys.local:8080\"\nSYMSVEL_APP_ORIGIN=http://manager.choralys.local\n");
        $publisher = new InterfaceApiOrigin();
        foreach (['bo', 'app', 'front'] as $scope) {
            $target = $this->root.'/'.$scope.'/.env.local';
            file_put_contents($target, "PUBLIC_OTHER=preserved\nPUBLIC_API_URL=http://wrong.local\n");
            self::assertSame(['changed' => true, 'environment' => ['PUBLIC_API_URL' => 'http://api.choralys.local:8080']], $publisher->publish($backend, $scope));
            self::assertSame("PUBLIC_OTHER=preserved\nPUBLIC_API_URL=http://api.choralys.local:8080\n", file_get_contents($target));
            self::assertFalse($publisher->publish($backend, $scope)['changed']);
        }
    }

    public function testLegacyWorkspaceWithoutMappingIsNotModified(): void
    {
        $publisher = new InterfaceApiOrigin();
        self::assertSame(['changed' => false, 'environment' => []], $publisher->publish($this->root.'/backend', 'app'));
        self::assertFileDoesNotExist($this->root.'/app/.env.local');
    }

    public function testRejectsOriginWithCredentialsBeforePublication(): void
    {
        file_put_contents($this->root.'/backend/.env.local', 'SYMSVEL_BACK_ORIGIN=https://user:secret@example.test');
        try {
            (new InterfaceApiOrigin())->publish($this->root.'/backend', 'app');
            self::fail('Invalid origin accepted.');
        } catch (\RuntimeException $error) {
            self::assertSame('interfaces.api_origin.invalid_origin', $error->getMessage());
        }
        self::assertFileDoesNotExist($this->root.'/app/.env.local');
    }
}
