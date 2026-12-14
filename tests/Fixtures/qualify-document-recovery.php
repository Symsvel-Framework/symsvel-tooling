<?php

declare(strict_types=1);

// Explicit standalone CI fixture using actual optional Documents sources.
if ($argc !== 4 || getenv('GITHUB_ACTIONS') !== 'true') {
    throw new RuntimeException('Run only with the isolated Documents CI checkout.');
}
$module = realpath($argv[1]);
if ($module === false || !is_file($module.'/vendor/autoload.php')) {
    throw new RuntimeException('Documents CI dependencies missing.');
}
$loader = require $module.'/vendor/autoload.php';
$loader->addPsr4('SymSvel\\Tooling\\', dirname(__DIR__, 2).'/src');
$users = realpath($argv[2]);
if ($users === false || !is_file($users.'/back/src/Recovery/UserAvatarRecovery.php')) {
    throw new RuntimeException('Users CI sources missing.');
}
$loader->addPsr4('SymSvel\\Module\\Users\\', $users.'/back/src');
$contents = realpath($argv[3]);
if ($contents === false || !is_file($contents.'/back/src/Editorial/EditorialDocuments.php')) {
    throw new RuntimeException('Contents CI sources missing.');
}
$loader->addPsr4('SymSvel\\Module\\Contents\\', $contents.'/back/src');
require_once $module.'/back/tests/Integration/DatabaseFixture.php';

use SymSvel\Module\Documents\DocumentService;
use SymSvel\Module\Documents\DocumentVisibility;
use SymSvel\Module\Documents\Persistence\DocumentRepository;
use SymSvel\Module\Documents\Recovery\DocumentRecovery;
use SymSvel\Module\Documents\Recovery\RecoveryStatus;
use SymSvel\Module\Documents\Storage\LocalStorageOperator;
use SymSvel\Module\Documents\Storage\StorageSpace;
use SymSvel\Module\Documents\Storage\StorageUrlResolver;
use SymSvel\Module\Documents\Tests\Integration\DatabaseFixture;
use SymSvel\Module\Documents\UploadPolicy;
use SymSvel\Tooling\Command\SymSvelDocumentRecoveryCommand;
use SymSvel\Tooling\Command\SymSvelDocumentRecoveryStatusCommand;
use SymSvel\Tooling\Installation\DocumentRecoveryRunner;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Yaml\Yaml;
use SymSvel\Tooling\Installation\DocumentStorageProvisioner;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;

function check(bool $result, string $message): void
{
    if (!$result) {
        throw new RuntimeException($message);
    }
}
function refused(callable $operation, string $code): void
{
    try {
        $operation();
    } catch (RuntimeException|InvalidArgumentException|DomainException $error) {
        check($error->getMessage() === $code, 'Unexpected recovery refusal: '.$error->getMessage());
        return;
    }
    throw new RuntimeException('Expected recovery refusal: '.$code);
}

putenv('SYMSVEL_DOCUMENTS_TEST_ENGINE=sqlite');
$workspace = sys_get_temp_dir().'/symsvel-recovery-runner-'.bin2hex(random_bytes(16));
$backend = $workspace.'/backend';
mkdir($backend.'/public', 0700, true);
mkdir($backend.'/src/Maintenance', 0700, true);
mkdir($workspace.'/.symsvel', 0700);
file_put_contents($workspace.'/.symsvel/setup.json', '{"schema":1,"status":"completed"}');
touch($workspace.'/.symsvel/maintenance-requests.lock');
// Only presence checks here: real Back HTTP gate is qualified separately.
touch($backend.'/public/index.php');
touch($backend.'/src/Maintenance/TechnicalMaintenance.php');
$connection = null;
try {
    $root = (new DocumentStorageProvisioner())->provision($backend)['root'];
    $connection = DatabaseFixture::connect();
    DatabaseFixture::migrate($connection);
    $repository = new DocumentRepository($connection);
    $storage = new LocalStorageOperator($root);
    $service = new DocumentService($repository, $storage, new StorageUrlResolver('https://cdn.example.test'));
    $recovery = new DocumentRecovery($repository, $storage);
    $runner = new DocumentRecoveryRunner();

    $create = static function () use ($service) {
        $source = fopen('php://temp', 'w+b');
        fwrite($source, 'Example text.');
        rewind($source);
        try {
            return $service->store($source, 'notes.txt', DocumentVisibility::PRIVATE, new UploadPolicy(1024, ['text/plain' => 'txt']));
        } finally {
            fclose($source);
        }
    };
    $keep = $create();
    $pending = $create();
    // Model an interrupted ready transition without altering the file.
    $connection->update('symsvel_documents', ['state' => 'pending'], ['id' => $pending->id]);
    $run = static fn (string $action, string $id, bool $writers = true, bool $volume = true, bool $absent = false, ?string $path = null) =>
        $runner->run($backend, $path ?? $root, $connection, $action, $id, $writers, $volume, $absent, 0);

    refused(fn () => $run('recover-creation', $pending->id, false), 'documents.recovery.writers_not_confirmed');
    refused(fn () => $run('recover-creation', $pending->id, true, false), 'documents.recovery.volume_not_confirmed');
    refused(fn () => $run('discard-missing-creation', $pending->id), 'documents.recovery.absence_not_confirmed');
    refused(fn () => $run('recover-creation', $pending->id, true, true, false, $workspace.'/missing'), 'documents.recovery.volume_unavailable');
    check(!file_exists($workspace.'/missing'), 'Recovery created missing storage.');
    $marker = $workspace.'/.symsvel/maintenance.json';
    file_put_contents($marker, '{"schema":1,"revision":"'.str_repeat('a', 40).'"}');
    $original = file_get_contents($marker);
    refused(fn () => $run('recover-creation', $pending->id), 'documents.recovery.delivery_active');
    check(file_get_contents($marker) === $original, 'Existing delivery marker changed.');
    unlink($marker);
    check($recovery->inspectCreation($pending->id) === RecoveryStatus::VERIFIED, 'Pending file not verified.');
    $run('recover-creation', $pending->id);
    check($service->find($pending->id) !== null, 'Creation not recovered.');

    $missing = $create();
    $connection->update('symsvel_documents', ['state' => 'pending'], ['id' => $missing->id]);
    check($storage->delete(StorageSpace::PRIVATE, $missing->storageKey), 'Fixture missing file not removed.');
    $run('discard-missing-creation', $missing->id, true, true, true);
    check($repository->findPending($missing->id) === null, 'Missing creation not discarded.');

    $repository->requestDeletion($pending->id);
    $run('resume-deletion', $pending->id);
    check(!$storage->exists(StorageSpace::PRIVATE, $pending->storageKey), 'Physical deletion not resumed.');
    check($repository->findDeletion($pending->id) === null, 'Deletion intent not cleared.');

    $deleted = $create();
    $repository->requestDeletion($deleted->id);
    check($storage->delete(StorageSpace::PRIVATE, $deleted->storageKey), 'Fixture deletion failed.');
    refused(fn () => $run('acknowledge-missing-deletion', $deleted->id), 'documents.recovery.absence_not_confirmed');
    check($repository->findDeletion($deleted->id) !== null, 'Unconfirmed absence cleared intent.');
    $run('acknowledge-missing-deletion', $deleted->id, true, true, true);
    check($recovery->deletionIds() === [] && $recovery->pendingIds() === [], 'Unexpected outstanding intents.');
    check($service->find($keep->id) !== null && file_get_contents($root.'/private/'.$keep->storageKey) === 'Example text.', 'Unrelated document altered.');
    check(!file_exists($marker), 'Offline recovery created persistent marker.');

    $translator = new Translator('de');
    $translator->setFallbackLocales(['en']);
    $translator->addLoader('yaml', new YamlFileLoader());
    foreach (['en', 'fr'] as $locale) {
        $translator->addResource('yaml', dirname(__DIR__, 2).'/translations/documents_recovery.'.$locale.'.yaml', $locale);
    }
    $key = 'documents.recovery.volume_unavailable';
    $english = $translator->trans($key, [], null, 'en');
    $french = $translator->trans($key, [], null, 'fr');
    check($english !== $key && $french !== $key && $english !== $french, 'Missing native translations.');
    check($translator->trans($key) === $english, 'English fallback failed.');
    $catalogues = [];
    foreach (['en', 'fr'] as $locale) {
        foreach (['documents_recovery', 'documents_recovery_cli', 'documents_provision'] as $domain) {
            $path = dirname(__DIR__, 2).'/translations/'.$domain.'.'.$locale.'.yaml';
            $translator->addResource('yaml', $path, $locale, $domain);
            $catalogues[$domain][$locale] = Yaml::parseFile($path);
        }
        $translator->addResource('yaml', $module.'/back/src/translations/documents.'.$locale.'.yaml', $locale, 'documents');
    }
    foreach ($catalogues as $domain => $languages) {
        check(array_keys($languages['en']) === array_keys($languages['fr']), 'Missing FR/EN CLI keys for '.$domain);
        foreach ($languages['en'] as $key => $message) {
            check(trim($message) !== '' && trim($languages['fr'][$key]) !== '', 'Empty CLI translation.');
            check($translator->trans($key, [], $domain, 'en') === $message, 'Native EN lookup failed.');
            check($translator->trans($key, [], $domain, 'fr') === $languages['fr'][$key], 'Native FR lookup failed.');
        }
    }

    // Exercise the real Symfony Console command with actual DB and storage.
    $next = $create();
    $connection->update('symsvel_documents', ['state' => 'pending'], ['id' => $next->id]);
    $command = new SymSvelDocumentRecoveryCommand($backend, $root, $connection, $translator, 'fr');
    check($command->getDescription() === $translator->trans('documents.cli.description', [], 'documents_recovery_cli', 'fr'), 'French command help not translated.');
    $tester = new CommandTester($command);
    $options = [
        'action' => 'recover-creation',
        'id' => $next->id,
        '--writers-stopped' => true,
        '--volume-confirmed' => true,
        '--locale' => 'fr',
    ];
    check($tester->execute($options) === 1, 'Unconfirmed HTTP baseline permitted mutation.');
    check(str_contains($tester->getDisplay(), $translator->trans('documents.cli.http_gate_required', [], 'documents_recovery_cli', 'fr')), 'Missing French baseline diagnostic.');
    check($repository->findPending($next->id) !== null, 'Refusal changed pending metadata.');
    $options['--http-gate-confirmed'] = true;
    $options['--writers-stopped'] = false;
    check($tester->execute($options) === 1, 'Unconfirmed writers permitted mutation.');
    check(str_contains($tester->getDisplay(), $french = $translator->trans('documents.recovery.writers_not_confirmed', [], 'documents_recovery', 'fr')), 'Missing French writer diagnostic.');
    $options['--writers-stopped'] = true;
    $options['--locale'] = 'de';
    check($tester->execute($options) === 0, 'Confirmed recovery command failed.');
    check(str_contains($tester->getDisplay(), $translator->trans('documents.cli.success', [], 'documents_recovery_cli', 'en')), 'Command English fallback failed.');
    check($service->find($next->id) !== null && $recovery->pendingIds() === [], 'CLI did not recover document.');

    // Repeating an already completed action is a translated refusal.
    check($tester->execute($options) === 1, 'Repeated recovery was silently accepted.');
    check(str_contains($tester->getDisplay(), $translator->trans('documents.lifecycle.recovery_conflict', [], 'documents', 'en')), 'Native lifecycle diagnostic missing.');
    check(!file_exists($marker), 'CLI created persistent maintenance marker.');
    // Read-only command: test pagination, actual byte status, missing volume,
    // refusal of ambiguous queries and unchanged metadata/files.
    $first = $create();
    $second = $create();
    $missing = $create();
    $wrong = $create();
    foreach ([$first, $second, $missing, $wrong] as $entry) {
        $connection->update('symsvel_documents', ['state' => 'pending'], ['id' => $entry->id]);
    }
    check($storage->delete(StorageSpace::PRIVATE, $missing->storageKey), 'Missing fixture preparation failed.');
    file_put_contents($root.'/private/'.$wrong->storageKey, 'Different text.');
    $removed = $create();
    $repository->requestDeletion($removed->id);
    $expectedIds = [$first->id, $second->id, $missing->id, $wrong->id];
    sort($expectedIds);
    $snapshot = static fn () => [
        $connection->fetchAllAssociative('SELECT * FROM symsvel_documents ORDER BY id'),
        $connection->fetchAllAssociative('SELECT * FROM symsvel_document_deletions ORDER BY id'),
    ];
    $before = $snapshot();
    $manifest = static function () use ($root): array {
        $entries = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($iterator as $entry) {
            $entries[$entry->getPathname()] = [$entry->getPerms(), $entry->isFile() ? hash_file('sha256', $entry->getPathname()) : null];
        }
        ksort($entries);
        return $entries;
    };
    $filesBefore = $manifest();

    $status = new CommandTester(new SymSvelDocumentRecoveryStatusCommand($backend, $root, $connection, $translator, 'fr'));
    $args = ['kind' => 'creation', '--limit' => '1', '--locale' => 'fr'];
    check($status->execute($args) === 0, 'First status page failed.');
    check(str_contains($status->getDisplay(), $expectedIds[0]) && !str_contains($status->getDisplay(), $expectedIds[1]), 'Status first page incorrect.');
    check(str_contains($status->getDisplay(), '--after='.$expectedIds[0]), 'Missing status cursor.');
    $args['--after'] = $expectedIds[0];
    check($status->execute($args) === 0 && str_contains($status->getDisplay(), $expectedIds[1]) && !str_contains($status->getDisplay(), $expectedIds[0]), 'Exclusive cursor failed.');

    foreach ([
        ['creation', $first->id, 'verified'],
        ['creation', $missing->id, 'not_visible'],
        ['creation', $wrong->id, 'mismatch'],
        ['creation', $keep->id, 'not_found'],
        ['deletion', $removed->id, 'present'],
    ] as [$kind, $id, $state]) {
        check($status->execute(['kind' => $kind, 'id' => $id, '--locale' => 'fr']) === 0, 'Status inspection failed.');
        check(str_contains($status->getDisplay(), $translator->trans('documents.cli.status_'.$state, [], 'documents_recovery_cli', 'fr')), 'Unexpected inspection status.');
    }
    check($status->execute(['kind' => 'creation', 'id' => $first->id, '--after' => $first->id]) === 1, 'Mixed listing and inspection accepted.');
    check($status->execute(['kind' => 'creation', '--limit' => '1001']) === 1, 'Unbounded page accepted.');
    $unmounted = new CommandTester(new SymSvelDocumentRecoveryStatusCommand($backend, $workspace.'/unmounted', $connection, $translator, 'en'));
    check($unmounted->execute(['kind' => 'deletion', '--locale' => 'de']) === 0 && str_contains($unmounted->getDisplay(), $removed->id), 'Metadata-only listing needs unavailable storage.');
    check($unmounted->execute(['kind' => 'deletion', 'id' => $removed->id, '--locale' => 'de']) === 1, 'Unavailable volume treated as missing file.');
    check(str_contains($unmounted->getDisplay(), $translator->trans('documents.recovery.volume_unavailable', [], 'documents_recovery', 'en')), 'Missing volume diagnostic or fallback.');
    check(!file_exists($workspace.'/unmounted'), 'Inspection provisioned storage.');
    check($snapshot() === $before && $manifest() === $filesBefore, 'Read-only inspection modified state.');
    check(!file_exists($marker), 'Read-only inspection created maintenance marker.');
    // Real Users source migrations and private files, using the existing
    // native CLI/lock/translation qualification workspace.
    $manager = $connection->createSchemaManager();
    $beforeUsers = $manager->introspectSchema();
    $afterUsers = clone $beforeUsers;
    foreach (['20200101000230', '20261115000002', '20261117000002', '20261127134501', '20261128101501', '20261203160000'] as $version) {
        require_once $users.'/Migration/Version'.$version.'.php';
        $class = 'DoctrineMigrations\\Version'.$version;
        (new $class($connection, new \Psr\Log\NullLogger()))->up($afterUsers);
    }
    foreach ($connection->getDatabasePlatform()->getAlterSchemaSQL($manager->createComparator()->compareSchemas($beforeUsers, $afterUsers)) as $sql) {
        $connection->executeStatement($sql);
    }
    foreach ([12, 34] as $owner) {
        $connection->insert('symsvel_users', [
            'id' => $owner, 'email' => $owner.'@example.test', 'password_hash' => '!TEST!',
            'enabled' => true, 'created_at' => '2026-12-01 10:00:00',
        ]);
    }

    $relations = new \SymSvel\Module\Users\Service\UserAvatarRelations($connection, $service);
    $avatars = new \SymSvel\Module\Users\Service\UserAvatarStorage($service);
    $upload = static function (int $owner, string $operation) use ($avatars, $workspace) {
        $path = tempnam($workspace, 'avatar-');
        file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLttAAAAABJRU5ErkJggg==', true));
        try {
            return $avatars->upload($owner, $operation, new \Symfony\Component\HttpFoundation\File\UploadedFile($path, 'avatar.png', 'image/png', UPLOAD_ERR_OK, true));
        } finally {
            unlink($path);
        }
    };
    $initial = $relations->beginUpload(12);
    $old = $upload(12, $initial);
    $relations->attach(12, $initial, $old);
    $otherOperation = $relations->beginUpload(34);
    $other = $upload(34, $otherOperation);
    $relations->attach(34, $otherOperation, $other);
    $abandoned = $relations->beginUpload(12);
    $new = $upload(12, $abandoned);
    $avatarArgs = ['kind' => 'avatar', 'id' => $abandoned, '--locale' => 'fr'];
    check($status->execute($avatarArgs) === 0, 'Avatar inspection failed.');
    check(str_contains($status->getDisplay(), $new->id), 'Avatar document correlation missing.');
    check(str_contains($status->getDisplay(), $translator->trans('documents.cli.avatar_phase_creating', [], 'documents_recovery_cli', 'fr')), 'Avatar inspection not translated.');
    check($status->execute(['kind' => 'avatar', '--limit' => '1']) === 0 && str_contains($status->getDisplay(), $abandoned), 'Avatar listing failed.');

    $avatarOptions = [
        'action' => 'abandon-avatar', 'id' => $abandoned, '--writers-stopped' => true,
        '--volume-confirmed' => true, '--locale' => 'fr',
    ];
    check($tester->execute($avatarOptions) === 1, 'Avatar recovery accepted unqualified HTTP gate.');
    $avatarOptions['--http-gate-confirmed'] = true;
    $avatarOptions['--writers-stopped'] = false;
    check($tester->execute($avatarOptions) === 1, 'Avatar recovery accepted running writers.');
    $avatarOptions['--writers-stopped'] = true;
    check($tester->execute($avatarOptions) === 0, 'Avatar recovery failed.');
    check($service->find($new->id) === null && $relations->current(12)?->id === $old->id, 'Avatar abandonment changed the old attachment.');
    check($relations->current(34)?->id === $other->id, 'Other avatar changed.');

    $cleanup = $relations->detach(12);
    $repository->requestDeletion($old->id);
    check($storage->delete(StorageSpace::PRIVATE, $old->storageKey), 'Prepare interrupted avatar deletion.');
    $avatarOptions['action'] = 'cleanup-avatar';
    $avatarOptions['id'] = $cleanup;
    $avatarOptions['--locale'] = 'de';
    check($tester->execute($avatarOptions) === 1, 'Missing avatar deletion acknowledged without confirmation.');
    $avatarOptions['--absence-confirmed'] = true;
    check($tester->execute($avatarOptions) === 0, 'Avatar cleanup resume failed.');
    check(str_contains($tester->getDisplay(), $translator->trans('documents.cli.success', [], 'documents_recovery_cli', 'en')), 'Avatar EN fallback failed.');
    check($repository->findDeletion($old->id) === null && $connection->fetchOne('SELECT COUNT(*) FROM symsvel_user_avatar_operations') == 0, 'Avatar intent not cleared.');
    check($relations->current(34)?->id === $other->id, 'Other account lost its avatar.');
    check(!file_exists($marker), 'Avatar recovery created persistent marker.');

    // Real Contents schema on the same isolated connection, using its own migrations.
    $beforeContents = $manager->introspectSchema();
    $afterContents = clone $beforeContents;
    foreach (glob($contents.'/Migration/Version*.php') as $path) {
        require_once $path;
        $class = 'DoctrineMigrations\\'.basename($path,'.php');
        (new $class($connection,new \Psr\Log\NullLogger()))->up($afterContents);
    }
    foreach ($connection->getDatabasePlatform()->getAlterSchemaSQL($manager->createComparator()->compareSchemas($beforeContents,$afterContents)) as $sql) {
        $connection->executeStatement($sql);
    }
    $editorial = DocumentRecoveryRunner::contentsRecovery($connection,$root);
    $contentRepo = new \SymSvel\Module\Contents\Persistence\ContentRepository($connection);
    $owner = $contentRepo->create('page');
    $contentRepo->addLocale($owner,'fr','recovery-test');
    $uploadImage = static function () use ($editorial,$owner,$workspace) {
        $path = tempnam($workspace,'image-');
        file_put_contents($path,base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a/l8AAAAASUVORK5CYII=',true));
        try {
            return $editorial->upload($owner,'fr',new \Symfony\Component\HttpFoundation\File\UploadedFile($path,'image.png','image/png',UPLOAD_ERR_OK,true));
        } finally {unlink($path);}
    };
    $protected = $uploadImage();
    $contentRepo->saveAndPublish($owner,'fr',0,'Title','Body',cover:$protected);
    $trial = $uploadImage();
    $document = $editorial->ownedDocument($owner,'fr',$trial);
    $connection->update('symsvel_content_uploads',['document_id'=>null,'deleting_document_id'=>$document->id],['id'=>$trial]);
    check($status->execute(['kind'=>'content-image','--limit'=>'1','--locale'=>'fr'])===0 && str_contains($status->getDisplay(),$trial),'Contents intent listing failed.');
    check($status->execute(['kind'=>'content-image','id'=>$trial,'--locale'=>'fr'])===0 && str_contains($status->getDisplay(),$document->id),'Contents intent inspection failed.');
    check($unmounted->execute(['kind'=>'content-image'])===0 && str_contains($unmounted->getDisplay(),$trial),'Offline Contents listing failed.');
    check($unmounted->execute(['kind'=>'content-image','id'=>$trial])===1,'Contents inspection accepted missing volume.');
    $options = ['action'=>'cleanup-content-image','id'=>$trial,'--writers-stopped'=>true,'--volume-confirmed'=>true,'--http-gate-confirmed'=>true,'--locale'=>'de'];
    check($tester->execute(array_replace($options,['--writers-stopped'=>false]))===1,'Contents recovery accepted running writers.');
    check($tester->execute($options)===0,'Contents image recovery failed.');
    check($editorial->inspect($trial)===null && !$storage->exists(StorageSpace::PRIVATE,$document->storageKey),'Contents intent or bytes remained.');
    check($editorial->ownedDocument($owner,'fr',$protected)!==null,'Protected image was altered.');
    $missingImage=$uploadImage();$missingDocument=$editorial->ownedDocument($owner,'fr',$missingImage);
    $connection->update('symsvel_content_uploads',['document_id'=>null,'deleting_document_id'=>$missingDocument->id],['id'=>$missingImage]);
    $service->delete($missingDocument->id);
    $options['id']=$missingImage;
    check($tester->execute($options)===1,'Contents recovery inferred absence.');
    $options['--absence-confirmed']=true;
    check($tester->execute($options)===0 && $editorial->inspect($missingImage)===null,'Confirmed Contents absence was not reconciled.');
    check(!file_exists($marker),'Contents recovery changed persistent maintenance state.');

    echo "Real Documents, Users and Contents recovery, Symfony Console, read-only status and FR/EN fallback qualified.\n";
} finally {
    try {
        if ($connection !== null) {
            try {
                if ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }
                // Users fixture owns these tables. Drop the restrictive
                // relation before either of its referenced parent tables.
                $schema = $connection->createSchemaManager();
                foreach (['symsvel_content_acceptances','symsvel_content_official_versions','symsvel_content_trash','symsvel_content_positions','symsvel_content_structure','symsvel_content_revision_covers','symsvel_content_revision_documents','symsvel_content_uploads','symsvel_content_exposure','symsvel_content_revisions','symsvel_content_locales','symsvel_contents','symsvel_user_avatar_operations', 'symsvel_user_avatars', 'symsvel_users'] as $table) {
                    if ($schema->tablesExist([$table])) {
                        $schema->dropTable($table);
                    }
                }
            } finally {
                DatabaseFixture::close($connection);
            }
        }
    } finally {
        (new Filesystem())->remove($workspace);
    }
}
