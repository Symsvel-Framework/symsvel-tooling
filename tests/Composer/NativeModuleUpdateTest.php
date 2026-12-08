<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Composer;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use SymSvel\Tooling\Composer\NativeModuleUpdate;
use SymSvel\Tooling\Update\ProjectChannel;
use SymSvel\Tooling\Update\WorkspaceDiagnostic;

final class NativeModuleUpdateTest extends TestCase
{
    private string $root;
    private string $backend;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/symsvel-native-adopt-'.bin2hex(random_bytes(8));
        $this->backend = $this->root.'/backend';
        mkdir($this->backend.'/config',0700,true);
        file_put_contents($this->backend.'/config/symsvel-native-modules.json',json_encode([
            'schema'=>1,'modules'=>['symsvel-framework/module-existing','symsvel-framework/module-editorial'],
            'components'=>['app'=>['symsvel-framework/module-users']],
        ],JSON_THROW_ON_ERROR));
        file_put_contents($this->backend.'/composer.json',json_encode(['require'=>['symsvel-framework/module-existing'=>'^1.0']],JSON_THROW_ON_ERROR));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    public function testStableAndPresentComponentAdoption(): void
    {
        ProjectChannel::write($this->backend,ProjectChannel::STABLE);
        self::assertSame(['symsvel-framework/module-editorial'],NativeModuleUpdate::prepare($this->backend)->arguments());
        mkdir($this->root.'/app');
        self::assertSame(['symsvel-framework/module-editorial','symsvel-framework/module-users'],NativeModuleUpdate::prepare($this->backend)->arguments());
        self::assertSame(['symsvel-framework/module-existing'=>'^1.0'],json_decode((string)file_get_contents($this->backend.'/composer.json'),true)['require']);
    }

    public function testDevAndExistingExplicitRequirement(): void
    {
        ProjectChannel::write($this->backend,ProjectChannel::DEV);
        self::assertSame(['symsvel-framework/module-editorial:dev-dev'],NativeModuleUpdate::prepare($this->backend)->arguments());
        file_put_contents($this->backend.'/composer.json',json_encode(['require'=>[
            'symsvel-framework/module-existing'=>'dev-dev','symsvel-framework/module-editorial'=>'dev-dev',
        ]],JSON_THROW_ON_ERROR));
        $plan = NativeModuleUpdate::prepare($this->backend);
        self::assertSame([],$plan->arguments());
        $plan->assertInstalled();
    }

    public function testDevelopmentOnlyConflictIsNotSilentlyPromoted(): void
    {
        ProjectChannel::write($this->backend,ProjectChannel::DEV);
        file_put_contents($this->backend.'/composer.json',json_encode(['require-dev'=>['symsvel-framework/module-editorial'=>'dev-main']],JSON_THROW_ON_ERROR));
        try {
            NativeModuleUpdate::prepare($this->backend);
            self::fail('Explicit dev-only dependency should require maintainer resolution.');
        } catch (\RuntimeException $error) {
            self::assertSame('native_adoption_dev_conflict',WorkspaceDiagnostic::reason($error));
        }
    }

    public function testActualComposerAdoptsStableAndDevPackagesWithoutEarlyScripts(): void
    {
        $probe = new \Symfony\Component\Process\Process(['composer','--version']);
        $probe->run();
        if (!$probe->isSuccessful()) {
            self::markTestSkipped('Composer executable unavailable.');
        }
        foreach ([ProjectChannel::STABLE=>'1.0.0', ProjectChannel::DEV=>'dev-dev'] as $channel=>$version) {
            $workspace = $this->root.'/'.$channel;
            $backend = $workspace.'/backend';
            $module = $workspace.'/module';
            mkdir($backend.'/config',0700,true);
            mkdir($module,0700,true);
            ProjectChannel::write($backend,$channel);
            file_put_contents($backend.'/config/symsvel-native-modules.json',json_encode([
                'schema'=>1,'modules'=>['symsvel-framework/module-editorial'],'components'=>[],
            ],JSON_THROW_ON_ERROR));
            file_put_contents($module.'/composer.json',json_encode([
                'name'=>'symsvel-framework/module-editorial','type'=>'library','version'=>$version,
            ],JSON_THROW_ON_ERROR));
            file_put_contents($backend.'/composer.json',json_encode([
                'name'=>'symsvel-test/native-adoption',
                'repositories'=>[
                    ['type'=>'path','url'=>'../module','options'=>['symlink'=>false]],
                    ['packagist.org'=>false],
                ],
                'config'=>['allow-plugins'=>false],
                'scripts'=>['post-update-cmd'=>['@php -r "file_put_contents(\'early-script\', \'ran\');"']],
            ],JSON_THROW_ON_ERROR));
            $run = static function (array $command) use ($backend): void {
                $process = new \Symfony\Component\Process\Process($command,$backend,['COMPOSER_DISABLE_NETWORK'=>'1']);
                $process->setTimeout(120);
                $process->mustRun();
            };
            $run(['composer','update','--no-scripts','--no-plugins','--no-interaction']);
            $before = file_get_contents($backend.'/composer.lock');
            $plan = NativeModuleUpdate::prepare($backend);
            $run(['composer','require',...$plan->arguments(),'--no-update','--no-scripts','--no-interaction']);
            self::assertSame($before,file_get_contents($backend.'/composer.lock'));
            self::assertDirectoryDoesNotExist($backend.'/vendor/symsvel-framework/module-editorial');
            self::assertFileDoesNotExist($backend.'/early-script');
            $run(['composer','update','--no-scripts','--no-interaction']);
            $plan->assertInstalled();
            self::assertDirectoryExists($backend.'/vendor/symsvel-framework/module-editorial');
            self::assertFileDoesNotExist($backend.'/early-script');
            self::assertSame([],NativeModuleUpdate::prepare($backend)->arguments());
        }
    }

    public function testInvalidPackageInInactiveScopeIsRejected(): void
    {
        ProjectChannel::write($this->backend,ProjectChannel::STABLE);
        file_put_contents($this->backend.'/config/symsvel-native-modules.json',json_encode([
            'schema'=>1,'modules'=>[],'components'=>['app'=>['other/vendor']],
        ],JSON_THROW_ON_ERROR));
        try {
            NativeModuleUpdate::prepare($this->backend);
            self::fail('Invalid package accepted.');
        } catch (\RuntimeException $error) {
            self::assertSame('native_package_invalid',WorkspaceDiagnostic::reason($error));
        }
    }
}
