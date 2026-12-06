<?php

declare(strict_types=1);

// Called by the standalone CLI, never from an HTTP request.
if (PHP_SAPI !== 'cli' || $argc !== 3 || !function_exists('posix_geteuid') || posix_geteuid() <= 0) {
    exit(1);
}
$backend = $argv[1];
$uid = filter_var($argv[2], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($uid === false || realpath($backend) !== $backend || basename($backend) !== 'backend') {
    exit(1);
}
require $backend.'/vendor/autoload.php';

use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use SymSvel\Tooling\Installation\LocalDocumentStorage;

$language = getenv('LC_ALL') ?: (getenv('LC_MESSAGES') ?: (getenv('LANG') ?: 'en'));
$locale = preg_match('/^fr(?:$|[_\-.@])/i', $language) ? 'fr' : 'en';
$translator = new Translator($locale);
$translator->setFallbackLocales(['en']);
$translator->addLoader('yaml', new YamlFileLoader());
foreach (['en', 'fr'] as $lang) {
    $translator->addResource('yaml', dirname(__DIR__).'/translations/documents_provision.'.$lang.'.yaml', $lang, 'documents_provision');
}
$notice = static function (string $key) use ($translator): void {
    $message = $translator->trans($key, [], 'documents_provision');
    if ($message === $key) {
        $message = $translator->trans('documents.provision.local_setup_failed', [], 'documents_provision');
    }
    fwrite(STDERR, '[symsvel] '.$message.PHP_EOL);
};
try {
    // Refuse to transfer the storage if Back cannot consume the qualified
    // local writer contract (e.g. an independently updated stable project).
    if (!method_exists(\App\Setup\DocumentStorageSetup::class, 'qualifiedLocalWriterUid')) {
        throw new \RuntimeException('documents.provision.local_setup_incompatible');
    }
    (new LocalDocumentStorage())->prepare($backend, $uid, $notice);
    $notice('documents.provision.local_setup_ready');
} catch (\Throwable $error) {
    $notice($error->getMessage());
    exit(1);
}
