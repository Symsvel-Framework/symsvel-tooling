<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Update;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use SymSvel\Tooling\Update\WorkspaceDatabaseTarget;
use SymSvel\Tooling\Update\WorkspaceDoctrineConnectionProbe;

final class WorkspaceDoctrineConnectionProbeTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/symsvel-doctrine-probe-'.bin2hex(random_bytes(8));
        mkdir($this->root.'/vendor', 0775, true);
        mkdir($this->root.'/src');
        // Minimal Runtime adapter for the subprocess contract. The assembled
        // Back application uses its own generated Symfony Runtime entry point.
        $autoload = var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true);
        file_put_contents($this->root.'/vendor/autoload_runtime.php', '<?php
require_once '.$autoload.';
require_once __DIR__."/../src/Kernel.php";
$app = require $_SERVER["SCRIPT_FILENAME"];
$runner = $app(["APP_ENV"=>getenv("APP_ENV"),"APP_DEBUG"=>false,"DATABASE_URL"=>getenv("DATABASE_URL")]);
exit($runner());
');
        file_put_contents($this->root.'/src/Kernel.php', <<<'PHP'
<?php
namespace App;
final class Kernel extends \Symfony\Component\HttpKernel\Kernel
{
    public function getProjectDir(): string { return dirname(__DIR__); }
    public function registerBundles(): iterable { return []; }
    public function registerContainerConfiguration(\Symfony\Component\Config\Loader\LoaderInterface $loader): void
    {
        $loader->load(static function (\Symfony\Component\DependencyInjection\ContainerBuilder $container): void {
            $container->register('doctrine', Registry::class)->setPublic(true);
        });
    }
}
final class Registry
{
    public function getConnectionNames(): array { return ['default'=>'fixture']; }
    public function getConnection(): \Doctrine\DBAL\Connection
    {
        if (is_file(dirname(__DIR__).'/connection-failure')) {
            throw new \RuntimeException('postgresql://fixture:secret@localhost/fixture');
        }
        $params = (new \Doctrine\DBAL\Tools\DsnParser(['postgresql'=>'pdo_pgsql']))->parse(getenv('DATABASE_URL'));
        $override = dirname(__DIR__).'/override.json';
        if (is_file($override)) {
            $params = json_decode(file_get_contents($override), true, 16, JSON_THROW_ON_ERROR) + $params;
        }
        return \Doctrine\DBAL\DriverManager::getConnection($params);
    }
}
PHP);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    public function testActualKernelContainerParametersAreComparedWithoutConnecting(): void
    {
        $target = WorkspaceDatabaseTarget::fromUrl('postgresql://fixture:secret@localhost:5432/fixture');
        $probe = new WorkspaceDoctrineConnectionProbe();
        $probe->assertMatches($this->root, $target, true);
        self::assertTrue($probe->required($this->root, true));

        file_put_contents($this->root.'/override.json', '{"dbname":"other"}');
        try {
            $probe->assertMatches($this->root, $target, true);
            self::fail('Mismatched kernel connection accepted.');
        } catch (\RuntimeException $error) {
            self::assertStringNotContainsString('secret', $error->getMessage());
            self::assertStringNotContainsString('postgresql://', $error->getMessage());
            self::assertNull($error->getPrevious());
        }
    }

    public function testPrivateConnectionFailureHasSafeLocalizedStage(): void
    {
        file_put_contents($this->root.'/connection-failure', '');
        $target = WorkspaceDatabaseTarget::fromUrl('postgresql://fixture:secret@localhost/fixture');
        try {
            (new WorkspaceDoctrineConnectionProbe())->assertMatches($this->root, $target, true);
            self::fail('Failed connection probe accepted.');
        } catch (\SymSvel\Tooling\Update\WorkspaceOperationException $error) {
            self::assertSame('database.doctrine_probe_connection_failed', $error->reason);
            self::assertStringNotContainsString('secret', $error->getMessage());
            self::assertStringNotContainsString('postgresql://', $error->getMessage());
            self::assertNull($error->getPrevious());
            self::assertNotSame(
                \SymSvel\Tooling\Update\WorkspaceDatabaseEnvironment::message('doctrine_probe_connection_failed', 'fr'),
                \SymSvel\Tooling\Update\WorkspaceDatabaseEnvironment::message('doctrine_probe_connection_failed', 'en')
            );
        }
    }

    public function testConfiguredWorkspaceCannotSkipMissingRuntime(): void
    {
        unlink($this->root.'/vendor/autoload_runtime.php');
        $target = WorkspaceDatabaseTarget::fromUrl('postgresql://fixture:secret@localhost/fixture');
        $this->expectException(\RuntimeException::class);
        (new WorkspaceDoctrineConnectionProbe())->assertMatches($this->root, $target, true);
    }
}
