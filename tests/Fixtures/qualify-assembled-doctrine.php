<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;
use SymSvel\Tooling\Update\WorkspaceDatabaseBackup;
use SymSvel\Tooling\Update\WorkspaceDatabaseEnvironment;
use SymSvel\Tooling\Update\WorkspaceDatabaseTarget;
use SymSvel\Tooling\Update\WorkspaceDoctrineConnectionProbe;
use SymSvel\Tooling\Update\WorkspaceSqlIdentity;

function check(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new LogicException($reason);
    }
}

$backend = realpath($argv[1] ?? '');
check(getenv('GITHUB_ACTIONS') === 'true' && getenv('RUNNER_ENVIRONMENT') === 'github-hosted'
    && PHP_OS_FAMILY === 'Linux' && $argc === 2 && $backend !== false
    && basename($backend) === 'backend' && is_file($backend.'/vendor/autoload_runtime.php')
    && is_file($backend.'/recovery-qualification.sqlite')
    && is_file($backend.'/.env.local') && getenv('SYMSVEL_CI_POSTGRES_PASSWORD') === 'symsvel_ci_only',
    'qualification.isolated_assembly_required');
require $backend.'/vendor/autoload.php';

// Validate this synthetic file independently before the deliberately
// sanitized transaction resolver. Do not expose Dotenv exception details.
try {
    $fixtureValues = (new \Symfony\Component\Dotenv\Dotenv())->parse(
        (string) file_get_contents($backend.'/.env.local')
    );
} catch (\Throwable) {
    throw new LogicException('qualification.invalid_fixture_dotenv');
}
check(($fixtureValues['APP_ENV'] ?? null) === 'dev'
    && ($fixtureValues['DATABASE_URL'] ?? null) === 'sqlite:///%kernel.project_dir%/recovery-qualification.sqlite'
    && ($fixtureValues['SYMSVEL_CORS_ALLOW_ORIGIN'] ?? null) === '^https://(bo|app|front)\.qualification\.test$',
    'qualification.unexpected_fixture_dotenv');
unset($fixtureValues);

$probe = new WorkspaceDoctrineConnectionProbe();
$environment = new WorkspaceDatabaseEnvironment();
$effective = $environment->resolve($backend);
$target = $environment->checkpointTarget($effective, true, false, $backend);
check($target !== null && $target->databaseFiles()[0] === $backend.'/recovery-qualification.sqlite',
    'qualification.sqlite_effective_target');
check($probe->required($backend, true), 'qualification.probe_required');
check($probe->assertMatches($backend, $target, true, true) === null, 'qualification.sqlite_parameters');
echo "SQLite: real Runtime and Doctrine connection parameters match\n";
$backup = new WorkspaceDatabaseBackup(strictDevelopmentRouting: true);
// Fixture-only observation of the exact native client identity code. No dump,
// schema changes or database restore are necessary to verify this contract.
$nativeIdentity = new ReflectionMethod(WorkspaceDatabaseBackup::class, 'readIdentity');

$password = (string) getenv('SYMSVEL_CI_POSTGRES_PASSWORD');
$setup = new \App\Setup\DatabaseConnectionConfig();
foreach (['postgresql' => 5432, 'mysql' => 3306, 'mariadb' => 3307] as $driver => $port) {
    $postgres = $driver === 'postgresql';
    $user = $postgres ? 'symsvel_ci' : 'root';
    // Use the real Setup contract, including native version detection.
    // DoctrineBundle 3.4.2 determines its default charset from the platform;
    // DBAL 4.6 PostgreSQL rejects an empty static server version.
    $scheme = $postgres ? 'postgresql' : 'mysql';
    try {
        $url = $setup->buildSelectedUrl($driver, '127.0.0.1', (string) $port, 'symsvel_rollback_ci', $user, $password);
    } catch (\Throwable) {
        throw new LogicException('qualification.setup_database_config.'.$driver);
    }
    $options = [];
    parse_str((string) parse_url($url, PHP_URL_QUERY), $options);
    check(isset($options['serverVersion']) && is_string($options['serverVersion']) && $options['serverVersion'] !== '',
        'qualification.setup_server_version.'.$driver);
    if (!$postgres) {
        check(($options['charset'] ?? null) === 'utf8mb4', 'qualification.setup_charset.'.$driver);
    }
    $target = WorkspaceDatabaseTarget::fromUrl($url, $backend);
    echo $driver.': qualifying parameters and native service'.PHP_EOL;
    check($probe->assertMatches($backend, $target, true) === null, 'qualification.doctrine_parameters.'.$driver);
    $actual = $nativeIdentity->invoke($backup, parse_url($target->checkpointUrl()), $scheme);
    check(is_array($actual), 'qualification.native_identity.'.$driver);
    echo $driver.': parameters and native service qualified; reading Doctrine identity'.PHP_EOL;
    $expected = $probe->assertMatches($backend, $target, true, true);
    check(is_array($expected) && ($expected[0] ?? null) === 'symsvel_rollback_ci', 'qualification.doctrine_identity.'.$driver);
    WorkspaceSqlIdentity::assertMatches($expected, $actual);
    if ($driver === 'mariadb') {
        check(stripos($expected[4], 'MariaDB') !== false, 'qualification.mariadb_server');
    }
    echo $driver.': real Doctrine connection and native client identity match'.PHP_EOL;
}

// Re-use the native cache-only path; verify SQLite again after booting the
// three network connections with the same compiled container and pinned URLs.
$cache = new Process([PHP_BINARY, 'scripts/symsvel-module-precache.php', '--cache-only'], $backend, timeout: 60);
$cache->mustRun();
$target = $environment->checkpointTarget($environment->resolve($backend), true, false, $backend);
check($target !== null && $probe->assertMatches($backend, $target, true, true) === null,
    'qualification.sqlite_after_cache_refresh');
echo "SQLite: real Runtime and Doctrine connection parameters match before and after native cache refresh\n";
