<?php

declare(strict_types=1);

// Thin CLI adapter: the existing ComposerTransactionRunner owns checkpoints,
// rollback, verification and deferred cleanup.
$operation = $argv[1] ?? '';
$args = array_slice($argv, 2);
// Usage errors must retain code 2 even if project autoload is unavailable.
// The emergency path reads the same native catalogue without installing anything.
$usage = static function (string $key, string $operation = ''): void {
    $locale = getenv('LC_ALL') ?: (getenv('LC_MESSAGES') ?: (getenv('LANG') ?: 'en'));
    $locale = preg_match('/^fr(?:$|[_\-.@])/i', $locale) ? 'fr' : 'en';
    $messages = require dirname(__DIR__).'/translations/workspace_diagnostic.'.$locale.'.php';
    fwrite(STDERR, '[symsvel] ['.$key.'] '.strtr($messages[$key], ['%operation%'=>$operation]).PHP_EOL);
};
if (in_array($operation, ['recovery:status', 'recovery:finalize'], true)) {
    $backend = getcwd();
    require_once $backend.'/vendor/autoload.php';
    exit((new \SymSvel\Tooling\Update\WorkspaceTransactionRecoveryCli())->run(
        $backend, $operation, $args,
        static function (string $message): void { fwrite(STDOUT, $message.PHP_EOL); },
        static function (string $message): void { fwrite(STDERR, $message.PHP_EOL); },
    ));
}
if (in_array($operation, ['record-back', 'update-back'], true)) {
    if ($args !== []) {
        $usage('launcher_back_usage', $operation);
        exit(2);
    }
    $backend = getcwd();
    require_once $backend.'/vendor/autoload.php';
    try {
        $updater = new \SymSvel\Tooling\Update\BackendNativeUpdater();
        if ($operation === 'record-back') {
            $updater->recordInstalled($backend);
        } else {
            $updater->update($backend, static function (string $output): void { echo $output; });
        }
        exit(0);
    } catch (Throwable $error) {
        fwrite(STDERR, "[symsvel] ".\SymSvel\Tooling\Update\WorkspaceDiagnostic::format($error).PHP_EOL);
        exit(1);
    }
}
if (!in_array($operation, ['require', 'update', 'remove'], true)) {
    $usage('launcher_unknown');
    exit(2);
}
if ($operation !== 'update' && ($args === [] || str_starts_with($args[0], '-'))) {
    $usage('launcher_package_usage', $operation);
    exit(2);
}
$dev = false;
$bootstrap = false;
$optionalBootstrap = false;
foreach ($args as $index => $argument) {
    if ($argument === '--bootstrap') {
        $bootstrap = true;
        unset($args[$index]);
    } elseif ($argument === '--bootstrap-optional') {
        $optionalBootstrap = true;
        unset($args[$index]);
    } elseif ($argument === '--dev') {
        $dev = true;
        unset($args[$index]);
    }
}
$args = array_values($args);
if ($dev && $operation === 'require' && isset($args[0]) && !str_contains($args[0], ':')) {
    $args[0] .= ':dev-dev';
}
$backend = getcwd();
require_once $backend.'/vendor/autoload.php';
try {
    if ($optionalBootstrap && $dev) {
        throw \SymSvel\Tooling\Composer\OptionalBootstrapGuard::error('operation');
    }
    if ($operation === 'update' && $args === [] && !$bootstrap && !$optionalBootstrap && !$dev) {
        (new \SymSvel\Tooling\Update\BackendNativeUpdater())->updateWorkspace(
            $backend,
            static function (string $output): void { echo $output; },
        );
        exit(0);
    }
    (new \SymSvel\Tooling\Composer\ComposerTransactionRunner())->run(
        $backend,
        array_merge([$operation], $args),
        static function (string $output): void { echo $output; },
        bootstrap: $bootstrap,
        optionalBootstrap: $optionalBootstrap,
    );
} catch (Throwable $error) {
    fwrite(STDERR, "[symsvel] ".\SymSvel\Tooling\Update\WorkspaceDiagnostic::format($error).PHP_EOL);
    exit(1);
}
