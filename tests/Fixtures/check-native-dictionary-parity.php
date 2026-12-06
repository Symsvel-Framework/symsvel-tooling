<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/src/I18n/TranslationSourceCatalog.php';

use SymSvel\Tooling\I18n\TranslationSourceCatalog;

// Only official sources cloned by CI; never inspect project-generated files.
$workspace = realpath($argv[1] ?? '') ?: throw new RuntimeException('Native dictionary workspace unavailable.');
$modules = [];
foreach (['admins', 'roles', 'acls', 'settings', 'mails', 'auth', 'users', 'languages', 'countries', 'two-factor', 'gdpr', 'tracking'] as $slug) {
    $path = $workspace.'/modules/'.$slug;
    $manifest = json_decode((string) file_get_contents($path.'/module.json'), true, 32, JSON_THROW_ON_ERROR);
    $modules[] = ['module' => $slug, 'path' => $path, 'components' => $manifest['components']];
}
foreach (['bo', 'app', 'front'] as $scope) {
    if (!is_dir($workspace.'/'.$scope.'/src/lib/translations/system')) {
        throw new RuntimeException('Native system dictionary missing: '.$scope);
    }
}
$catalog = new TranslationSourceCatalog();
$inventory = $catalog->collect($workspace.'/backend', $modules);
$expected = [
    'bo.system', 'app.system', 'front.system',
    'bo.admins', 'bo.roles', 'bo.acls', 'bo.settings', 'bo.languages', 'bo.countries',
    'bo.auth', 'app.auth', 'bo.users', 'app.users', 'bo.two-factor', 'app.two-factor',
    'app.gdpr', 'front.gdpr', 'bo.tracking',
];
$owners = [];
foreach ($inventory['entries'] as $entry) {
    $owners[$entry['scope'].'.'.$entry['module']] = true;
}
foreach ($expected as $owner) {
    if (!isset($owners[$owner])) {
        throw new RuntimeException('Native dictionary missing: '.$owner);
    }
}
printf("Native EN/FR dictionary parity: %d keys in %d dictionaries.\n", $catalog->assertNativeBilingual($inventory), count($owners));
