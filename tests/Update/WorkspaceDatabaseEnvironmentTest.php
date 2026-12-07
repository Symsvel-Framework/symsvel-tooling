<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Update;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use SymSvel\Tooling\Update\WorkspaceDatabaseEnvironment;

final class WorkspaceDatabaseEnvironmentTest extends TestCase
{
    private string $root;
    private const DEFAULT = 'sqlite:///%kernel.project_dir%/var/bootstrap.sqlite';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/symsvel-db-env-'.bin2hex(random_bytes(8));
        mkdir($this->root);
        file_put_contents($this->root.'/.env', 'APP_ENV=dev'."\n".'DATABASE_URL="'.self::DEFAULT.'"'."\n");
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    public function testBaseExampleDoesNotAuthorizeCheckpoint(): void
    {
        self::assertSame(['environment' => 'dev', 'url' => self::DEFAULT, 'explicit' => false], $this->resolve());
    }

    public function testNativeLayerPrecedenceAndInterpolation(): void
    {
        file_put_contents($this->root.'/.env.local', 'DATABASE_URL="postgresql://localhost/local"'."\n");
        file_put_contents($this->root.'/.env.dev', 'DB_NAME=dev_layer'."\n");
        file_put_contents($this->root.'/.env.dev.local', 'DATABASE_URL="postgresql://localhost/$DB_NAME"'."\n");
        self::assertSame(['environment' => 'dev', 'url' => 'postgresql://localhost/dev_layer', 'explicit' => true], $this->resolve());
        self::assertSame('postgresql://localhost/external', $this->resolve(['DATABASE_URL' => 'postgresql://localhost/external'])['url']);
        self::assertSame('postgresql://localhost/external', $this->resolve(['DATABASE_URL' => 'postgresql://localhost/external'])['url']);
    }

    public function testCompiledEnvironmentAndTestPrecedence(): void
    {
        file_put_contents($this->root.'/.env.local', 'DATABASE_URL="postgresql://localhost/local"'."\n");
        file_put_contents($this->root.'/.env.local.php', '<?php return ["APP_ENV"=>"dev","DATABASE_URL"=>"postgresql://localhost/compiled"];');
        self::assertSame('postgresql://localhost/compiled', $this->resolve()['url']);
        file_put_contents($this->root.'/.env.test', 'DATABASE_URL="postgresql://localhost/testing"'."\n");
        self::assertSame(['environment' => 'test', 'url' => 'postgresql://localhost/testing', 'explicit' => true], $this->resolve(['APP_ENV' => 'test']));
    }

    public function testEffectiveEnvironmentOnlyTargetAndExplicitPinning(): void
    {
        file_put_contents($this->root.'/.env.local', 'DATABASE_URL="postgresql://user:local@localhost/local"'."\n");
        $resolver = new WorkspaceDatabaseEnvironment();
        $effective = $this->resolve(['DATABASE_URL' => 'postgresql://user:secret@localhost/external']);
        $target = $resolver->checkpointTarget($effective, true, false);
        self::assertNotNull($target);
        self::assertSame(['APP_ENV' => 'dev', 'DATABASE_URL' => $effective['url']], $target->childEnvironment());
        self::assertSame('postgresql://user:secret@localhost:5432/external', $target->checkpointUrl());
        unlink($this->root.'/.env.local');
        self::assertSame($target->checkpointUrl(), $resolver->checkpointTarget($this->resolve(['DATABASE_URL' => $effective['url']]), true, false)?->checkpointUrl());
    }

    public function testConfiguredExampleAndBootstrapWithExternalDatabaseFailClosed(): void
    {
        $resolver = new WorkspaceDatabaseEnvironment();
        self::assertNull($resolver->checkpointTarget($this->resolve(), false, true));
        foreach ([
            [$this->resolve(), true, false],
            [$this->resolve(['DATABASE_URL' => 'postgresql://user:secret@localhost/external']), false, true],
            [['environment' => 'test', 'url' => 'postgresql://user:secret@localhost/local', 'explicit' => true], true, false],
            [['environment' => 'dev', 'url' => 'postgresql://user:secret@localhost/local?dbname=other', 'explicit' => true], true, false],
            [['environment' => 'dev', 'url' => 'sqlite:///%kernel.project_dir%/var/local.sqlite', 'explicit' => true], true, false],
        ] as [$effective, $configured, $bootstrap]) {
            try {
                $resolver->checkpointTarget($effective, $configured, $bootstrap);
                self::fail('Unsafe checkpoint authorized.');
            } catch (\RuntimeException $error) {
                self::assertStringNotContainsString('secret', $error->getMessage());
                self::assertStringNotContainsString('postgresql://', $error->getMessage());
            }
        }
    }

    public function testTranslationsHaveIdenticalKeysAndEnglishFallback(): void
    {
        $path = dirname(__DIR__, 2).'/translations/';
        $en = require $path.'workspace_database.en.php';
        $fr = require $path.'workspace_database.fr.php';
        self::assertSame(array_keys($en), array_keys($fr));
        foreach ($en as $key => $message) {
            self::assertNotSame('', $fr[$key]);
            self::assertSame($message, WorkspaceDatabaseEnvironment::message($key, 'de'));
            self::assertSame($fr[$key], WorkspaceDatabaseEnvironment::message($key, 'fr_FR'));
        }
    }

    private function resolve(array $environment = []): array
    {
        // Start from a deterministic OS environment, without values inherited
        // from the PHPUnit application's own Dotenv bootstrap.
        $environment += ['APP_ENV' => false, 'DATABASE_URL' => false, 'DB_NAME' => false, 'SYMFONY_DOTENV_VARS' => false];
        $script = <<<'PHP'
require $argv[1];
echo json_encode((new \SymSvel\Tooling\Update\WorkspaceDatabaseEnvironment())->resolve($argv[2]), JSON_THROW_ON_ERROR);
PHP;
        $process = new Process([PHP_BINARY, '-r', $script, '--', dirname(__DIR__, 2).'/vendor/autoload.php', $this->root], $this->root, $environment);
        $process->setTimeout(40);
        $process->mustRun();
        return json_decode($process->getOutput(), true, 16, JSON_THROW_ON_ERROR);
    }
}
