<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Fixtures;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Contents\Declaration\ContentCatalogue;
use SymSvel\Module\Contents\Editorial\EditorialDocuments;
use SymSvel\Module\Contents\Editorial\EditorialHtml;
use SymSvel\Module\Contents\Persistence\ContentRepository;
use SymSvel\Module\Contents\Publication\ContentExposure;
use SymSvel\Module\Contents\Tests\Integration\DatabaseFixture;
use SymSvel\Module\Documents\DocumentService;
use SymSvel\Module\Documents\Image\ImageDecodeBudget;
use SymSvel\Module\Documents\Image\ImageGenerationService;
use SymSvel\Module\Documents\Image\ImageGenerationWriter;
use SymSvel\Module\Documents\Image\ImagePolicy;
use SymSvel\Module\Documents\Image\ImagePublicProjectionService;
use SymSvel\Module\Documents\Image\ImageUsage;
use SymSvel\Module\Documents\Image\ImageWorkerClient;
use SymSvel\Module\Documents\Image\LinuxImageWorkerLimits;
use SymSvel\Module\Documents\Persistence\DocumentRepository;
use SymSvel\Module\Documents\Persistence\ImageGenerationRepository;
use SymSvel\Module\Documents\Persistence\ImagePublicProjectionRepository;
use SymSvel\Module\Documents\Recovery\DocumentRecovery;
use SymSvel\Module\Documents\Storage\LocalStorageOperator;
use SymSvel\Module\Documents\Storage\StorageUrlResolver;
use SymSvel\Module\Languages\Service\LanguageCatalog;
use SymSvel\Module\Languages\Service\LanguagesSettingDefinitionProvider;
use SymSvel\Module\Settings\Entity\Setting;
use SymSvel\Module\Settings\Repository\SettingRepository;
use SymSvel\Module\Settings\Service\SettingKeyQualifier;
use SymSvel\Module\Settings\Service\SettingManager;
use SymSvel\Module\Settings\Service\SettingRegistry;
use SymSvel\Module\Settings\Service\SettingSecretCipher;
use SymSvel\Tooling\Command\SymSvelDocumentRecoveryCommand;
use SymSvel\Tooling\Command\SymSvelDocumentRecoveryStatusCommand;
use SymSvel\Tooling\Command\SymSvelProjectionVerifyCommand;
use SymSvel\Tooling\Installation\DocumentRecoveryRunner;
use SymSvel\Tooling\Installation\DocumentStorageProvisioner;
use SymSvel\Tooling\Installation\TechnicalMaintenanceState;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Component\Yaml\Yaml;

/** Run only with the pinned Contents dependency checkout in isolated CI. */
final class ProjectionRecoveryQualificationTest extends TestCase
{
    public function testRealCommandsRetainOwnerEvidenceAndRequireConfirmedMaintenance(): void
    {
        $module=getenv('SYMSVEL_TOOLING_PROJECTION_CONTENTS');
        self::assertNotFalse($module);
        self::assertSame('true',getenv('GITHUB_ACTIONS'));
        self::assertTrue(function_exists('imagepng') && function_exists('posix_setrlimit') && function_exists('pcntl_alarm'));
        $loader=require $module.'/vendor/autoload.php';
        $loader->addPsr4('SymSvel\\Tooling\\',dirname(__DIR__,2).'/src');
        require_once $module.'/back/tests/Integration/DatabaseFixture.php';

        $workspace=sys_get_temp_dir().'/symsvel-projection-tooling-'.bin2hex(random_bytes(12));
        $backend=$workspace.'/backend';
        mkdir($backend.'/public',0700,true);
        mkdir($backend.'/src/Maintenance',0700,true);
        mkdir($workspace.'/.symsvel',0700);
        touch($backend.'/public/index.php');
        touch($backend.'/src/Maintenance/TechnicalMaintenance.php');
        file_put_contents($workspace.'/.symsvel/setup.json','{"schema":1,"status":"completed"}');
        (new TechnicalMaintenanceState())->initializeLocks($workspace);
        $db=DatabaseFixture::connect();
        try {
            DatabaseFixture::migrate($db);
            $root=(new DocumentStorageProvisioner())->provision($backend)['root'];
            $config=ORMSetup::createAttributeMetadataConfiguration([dirname((new \ReflectionClass(Setting::class))->getFileName())],true);
            $config->enableNativeLazyObjects(true);
            $em=new EntityManager($db,$config);
            (new SchemaTool($em))->createSchema([$em->getClassMetadata(Setting::class)]);
            $registry=$this->createStub(ManagerRegistry::class);
            $registry->method('getManagerForClass')->willReturn($em);
            $definitions=new SettingRegistry([]);
            $definitions->registerOwned(new LanguagesSettingDefinitionProvider(),'languages',new SettingKeyQualifier());
            $settings=new SettingManager($definitions,new SettingRepository($registry),$em,new SettingSecretCipher('qualification-secret'));
            $schema=new Schema();
            $table=$schema->createTable('symsvel_languages');
            $table->addColumn('iso_code','string',['length'=>20]);
            $table->addColumn('name','string',['length'=>150]);
            $table->addColumn('active','boolean',['default'=>false]);
            $table->addColumn('pre_open','boolean',['default'=>false]);
            $table->setPrimaryKey(['iso_code']);
            foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) $db->executeStatement($sql);
            $db->insert('symsvel_languages',['iso_code'=>'fr','name'=>'Français','active'=>false,'pre_open'=>false]);
            $languages=new LanguageCatalog($db,$settings);
            $languages->initializePrimary('fr');
            $contents=new ContentRepository($db);
            $exposure=new ContentExposure($db,$contents,new ContentCatalogue([]),$languages,new EditorialHtml());
            $documents=new DocumentRepository($db);
            $storage=new LocalStorageOperator($root);
            $integrity=new DocumentRecovery($documents,$storage);
            $editorial=new EditorialDocuments($db,$contents,
                new DocumentService($documents,$storage,new StorageUrlResolver('https://cdn.example.test')),$integrity);
            $generations=new ImageGenerationRepository($db);
            $native=new ImagePublicProjectionRepository($db);
            $publisher=new ImagePublicProjectionService($documents,$generations,$native,$storage);
            [$journal,$recovery]=DocumentRecoveryRunner::projectionServices($db,$root,$exposure);
            $content=$contents->create('page');
            $contents->addLocale($content,'fr','source');
            $file=$workspace.'/source.png';
            $image=imagecreatetruecolor(3840,960);
            imagepng($image,$file);
            unset($image);
            $upload=DatabaseFixture::legacyImage($db,$editorial,$content,'fr',new UploadedFile($file,'source.png','image/png',UPLOAD_ERR_OK,true));
            $original=$editorial->ownedDocument($content,'fr',$upload);
            self::assertNotNull($original);
            $service=new ImageGenerationService($documents,$storage,
                new ImageWorkerClient($root,new ImageDecodeBudget(4_000_000,128*1024*1024),
                    new LinuxImageWorkerLimits(768*1024*1024,15,25,16*1024*1024),1048576,30,PHP_BINARY),
                new ImageGenerationWriter($documents,$generations,$storage));
            $policy=new ImagePolicy();
            $revision=str_repeat('a',64);
            $warning=$service->begin($original->id,$policy,$revision,ImageUsage::Gallery);
            $generation=$service->confirm($original->id,$policy,$revision,ImageUsage::Gallery,$warning,true);
            $db->insert('symsvel_content_image_generations',[
                'upload_id'=>$upload,'image_usage'=>'gallery','generation_id'=>$generation->id,
            ]);
            $contents->saveAndPublish($content,'fr',0,'Source','Body',attachments:[$upload]);
            $exposure->change($content,'front','public',0);
            $db->transactional(fn () => $journal->reconcileInTransaction('front','fr',$content));
            $ids=array_column($journal->attemptsForContent($content),'id','slot');
            $id=$ids['thumbnail'];
            $abandoned=$ids['list'];
            foreach ([$id,$abandoned] as $attempt) $db->transactional(fn () => $journal->claimInTransaction($attempt));
            $ready=$publisher->prepare($generation->id,'thumbnail',$id);
            $publisher->publishAuthorized($id);
            $publisher->prepare($generation->id,'list',$abandoned);

            $translator=new Translator('fr');
            $translator->setFallbackLocales(['en']);
            $translator->addLoader('yaml',new YamlFileLoader());
            $catalogues=[];
            foreach (['en','fr'] as $locale) {
                foreach (['documents_recovery_cli','documents_recovery','documents_provision'] as $domain) {
                    $path=dirname(__DIR__,2).'/translations/'.$domain.'.'.$locale.'.yaml';
                    $translator->addResource('yaml',$path,$locale,$domain);
                    $catalogues[$domain][$locale]=Yaml::parseFile($path);
                }
            }
            foreach ($catalogues as $domain=>$values) {
                self::assertSame(array_keys($values['en']),array_keys($values['fr']));
                foreach ($values['en'] as $key=>$message) {
                    self::assertNotSame('',$message);
                    self::assertNotSame('',$values['fr'][$key]);
                    self::assertSame($message,$translator->trans($key,[],$domain,'en'));
                    self::assertSame($values['fr'][$key],$translator->trans($key,[],$domain,'fr'));
                }
            }

            $verify=new CommandTester(new SymSvelProjectionVerifyCommand($journal,$translator,'fr'));
            self::assertSame(1,$verify->execute([]));
            self::assertStringContainsString($translator->trans('documents.cli.projection_verify_failure',[],'documents_recovery_cli','fr'),$verify->getDisplay());
            self::assertSame('publishing',$journal->find($id)['state']);
            self::assertFileExists($root.'/public/'.$ready->document->storageKey);
            $command=new CommandTester(new SymSvelDocumentRecoveryCommand($backend,$root,$db,$translator,'fr',projectionExposure:$exposure));
            $status=new CommandTester(new SymSvelDocumentRecoveryStatusCommand($backend,$root,$db,$translator,'fr',projectionExposure:$exposure));
            self::assertSame(0,$status->execute(['kind'=>'content-projection','--limit'=>'1']));
            self::assertStringContainsString('--after=',$status->getDisplay());
            self::assertSame(0,$status->execute(['kind'=>'content-projection','id'=>$id]));
            self::assertStringContainsString($ready->document->storageKey,$status->getDisplay());
            self::assertStringContainsString($translator->trans('documents.cli.projection_phase_publishing',[],'documents_recovery_cli','fr'),$status->getDisplay());
            $base=['--writers-stopped'=>true,'--volume-confirmed'=>true,'--http-gate-confirmed'=>true];
            $options=['action'=>'recover-content-projection','id'=>$id]+$base;
            self::assertSame(1,$command->execute(array_replace($options,['--http-gate-confirmed'=>false])));
            self::assertSame(1,$command->execute(array_replace($options,['--writers-stopped'=>false])));
            self::assertSame(1,$command->execute(array_replace($options,['--volume-confirmed'=>false])));
            self::assertSame('publishing',$journal->find($id)['state']);
            self::assertSame(0,$command->execute($options),$command->getDisplay());
            self::assertSame('ready',$journal->find($id)['state']);
            self::assertSame(1,$command->execute(['action'=>'stage-abandoned-content-projection','id'=>$abandoned]+$base));
            $exposure->change($content,'front','hidden',1);
            $db->transactional(fn () => $journal->reconcileInTransaction('front','fr',$content));
            $db->transactional(fn () => $journal->stageWithdrawalInTransaction($id));
            self::assertSame(0,$command->execute(['action'=>'resume-content-projection-withdrawal','id'=>$id]+$base),$command->getDisplay());
            self::assertNull($journal->find($id));
            self::assertNull($documents->findDeletion($id));
            self::assertFileDoesNotExist($root.'/public/'.$ready->document->storageKey);
            self::assertSame(0,$command->execute(['action'=>'stage-abandoned-content-projection','id'=>$abandoned]+$base),$command->getDisplay());
            self::assertNotNull($documents->findDeletion($abandoned));
            $missing=['action'=>'acknowledge-missing-content-projection','id'=>$abandoned]+$base;
            self::assertSame(1,$command->execute($missing));
            self::assertNotNull($journal->find($abandoned));
            self::assertSame(0,$command->execute($missing+['--absence-confirmed'=>true,'--locale'=>'de']),$command->getDisplay());
            self::assertStringContainsString($translator->trans('documents.cli.success',[],'documents_recovery_cli','en'),$command->getDisplay());
            self::assertNull($journal->find($abandoned));
            self::assertNull($documents->findDeletion($abandoned));
            self::assertFileExists($root.'/private/'.$original->storageKey);
            // The other reservations were never claimed. Explicitly cancel
            // under the fixture's exclusive maintenance context, not verify.
            foreach ($journal->attemptsForContent($content) as $attempt) {
                $db->transactional(fn () => $journal->cancelUnusedReservationInTransaction($attempt['id']));
            }
            self::assertSame(0,$verify->execute(['--locale'=>'de']),$verify->getDisplay());
            self::assertStringContainsString($translator->trans('documents.cli.projection_verify_success',[],'documents_recovery_cli','en'),$verify->getDisplay());
            self::assertSame([],$journal->attemptsForContent($content));
            self::assertFileExists($root.'/private/'.$original->storageKey);
            self::assertFileDoesNotExist($workspace.'/.symsvel/maintenance.json');
        } finally {
            DatabaseFixture::close($db);
            (new Filesystem())->remove($workspace);
        }
    }
}
