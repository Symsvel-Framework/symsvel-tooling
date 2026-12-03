<?php

declare(strict_types=1);

// Explicit standalone CI fixture using actual optional Documents sources.
if ($argc !== 2 || getenv('GITHUB_ACTIONS') !== 'true') {
    throw new RuntimeException('Run only with the isolated Documents CI checkout.');
}
$module = realpath($argv[1]);
if ($module === false || !is_file($module.'/vendor/autoload.php')) {
    throw new RuntimeException('Documents CI dependencies missing.');
}
$loader = require $module.'/vendor/autoload.php';
$loader->addPsr4('SymSvel\\Tooling\\', dirname(__DIR__, 2).'/src');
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
    echo "Real Documents recovery runner, Symfony Console, read-only status and FR/EN fallback qualified.\n";
} finally {
    try {
        if ($connection !== null) {
            DatabaseFixture::close($connection);
        }
    } finally {
        (new Filesystem())->remove($workspace);
    }
}
