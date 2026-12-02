<?php

declare(strict_types=1);

// Internal transport adapter, intentionally outside the public directory.
// These classes have no Composer dependencies and survive replacement of vendor.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
require_once dirname(__DIR__).'/src/Installation/SetupState.php';
require_once dirname(__DIR__).'/src/Installation/TechnicalMaintenanceState.php';
require_once dirname(__DIR__).'/src/Installation/GitProductionDelivery.php';

try {
    if (count($argv) < 6 || $argv[4] !== '--') {
        throw new InvalidArgumentException('Usage: symsvel-production-deliver.php BACKEND SHA RUNTIME_USER -- COMMAND [ARGUMENTS...]');
    }
    (new \SymSvel\Tooling\Installation\GitProductionDelivery())->run($argv[1], $argv[2], array_slice($argv, 5), $argv[3]);
    fwrite(STDOUT, "Native production delivery verified; technical maintenance released.\n");
    exit(0);
} catch (Throwable $failure) {
    // The transport and readiness command already report their own diagnostics.
    // Avoid leaking arbitrary child/SQL exceptions or environment values.
    fwrite(STDERR, "Native production delivery refused or interrupted. Inspect private state and delivery logs before retrying.\n");
    if ($failure instanceof DomainException || $failure instanceof InvalidArgumentException) {
        fwrite(STDERR, $failure->getMessage().PHP_EOL);
    }
    exit(1);
}
