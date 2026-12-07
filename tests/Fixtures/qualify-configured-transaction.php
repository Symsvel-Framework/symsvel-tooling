<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;
use SymSvel\Tooling\Composer\ComposerTransactionRunner;
use SymSvel\Tooling\Update\WorkspaceDatabaseEnvironment;
use SymSvel\Tooling\Update\WorkspaceDiagnostic;
use SymSvel\Tooling\Update\WorkspaceSqliteIntegrity;
use SymSvel\Tooling\Update\WorkspaceTransactionLock;

function check(bool $ok, string $reason): void
{
    if (!$ok) throw new LogicException($reason);
}

$backend = realpath($argv[1] ?? '');
$cli = realpath($argv[2] ?? '');
check(PHP_OS_FAMILY === 'Linux' && getenv('GITHUB_ACTIONS') === 'true'
    && getenv('RUNNER_ENVIRONMENT') === 'github-hosted' && $argc === 3
    && $backend !== false && basename($backend) === 'backend' && $cli !== false
    && is_file($backend.'/recovery-qualification.sqlite') && is_file($backend.'/.env.local')
    && is_link($backend.'/vendor/symsvel-framework/tooling')
    && getenv('DATABASE_URL') === false, 'configured.isolated_assembly_required');
require $backend.'/vendor/autoload.php';
$workspace = dirname($backend);
$database = $backend.'/recovery-qualification.sqlite';
$state = $workspace.'/.symsvel/setup.json';
check(!file_exists($state), 'configured.setup_already_exists');
$environment = (new WorkspaceDatabaseEnvironment())->resolve($backend);
$target = (new WorkspaceDatabaseEnvironment())->checkpointTarget($environment, true, false, $backend);
check($target !== null && $target->databaseFiles() === [$database, $database.'-wal', $database.'-shm', $database.'-journal'],
    'configured.unexpected_database');

function command(array $args, string $cwd, array $env = []): void
{
    $process = new Process($args, $cwd, $env, timeout: 300);
    $process->mustRun(static function (string $type, string $output): void { echo $output; });
}

// Bootstrap verification is deliberately restricted to database_ready.
// Once Setup is completed, use the normal ORM repository through the actual
// generated Runtime in a fresh process. Never reopen Setup to check recovery.
function verifyCompletedAdmin(string $backend, array $env): void
{
    $state = (new \SymSvel\Tooling\Installation\SetupState())->read(dirname($backend));
    check($state === \SymSvel\Tooling\Installation\SetupState::COMPLETED, 'configured.setup_not_completed');
    $source = <<<'PHP'
<?php
$backend = $_SERVER['argv'][1];
require_once $backend.'/vendor/autoload_runtime.php';

return static function (array $context) use ($backend): \Closure {
    return static function () use ($context, $backend): int {
        try {
            if (($context['APP_ENV'] ?? null) !== 'dev'
                || ($context['DATABASE_URL'] ?? null) !== getenv('DATABASE_URL')) {
                return 1;
            }
            $kernel = new \App\Kernel($context['APP_ENV'], (bool) ($context['APP_DEBUG'] ?? false));
            if (realpath($kernel->getProjectDir()) !== realpath($backend)) {
                return 1;
            }
            try {
                $kernel->boot();
                $admins = $kernel->getContainer()->get('doctrine')->getRepository(\SymSvel\Module\Admins\Entity\Admin::class);
                $admin = $admins->findOneBy(['email'=>'dev@qualification.test']);
                if ($admins->count([]) !== 1 || $admin === null || $admin->getId() === null
                    || $admin->getRoleCode() !== 'ROLE_DEV' || !$admin->isEnabled()
                    || $admin->isInvitationPending() || $admin->getEmailVerifiedAt() === null
                    || $admin->getLanguage() !== 'en'
                    || !password_verify('Qualification-Only-2026!', $admin->getPasswordHash())) {
                    return 2;
                }
            } finally {
                $kernel->shutdown();
            }
            return 0;
        } catch (\Throwable) {
            // Fixed status only: no private ORM exception or credentials.
            return 3;
        }
    };
};
PHP;
    $script = tempnam(sys_get_temp_dir(), 'symsvel-configured-admin-');
    check($script !== false, 'configured.admin_probe_create');
    try {
        check(file_put_contents($script, $source) === strlen($source), 'configured.admin_probe_write');
        $process = new Process([PHP_BINARY, $script, $backend], $backend, $env, timeout: 60);
        $process->disableOutput();
        $process->run();
        check($process->isSuccessful(), 'configured.completed_admin_probe_failed');
    } finally {
        unlink($script);
    }
    echo "Completed Setup: initial administrator read and password verified through real Doctrine ORM.\n";
}

$env = $target->childEnvironment();
file_put_contents($state, '{"schema":1,"status":"running"}');
command([PHP_BINARY, 'bin/console', 'doctrine:migrations:execute', 'DoctrineMigrations\Version20000000000000', '--up', '--no-interaction'], $backend, $env);
command([PHP_BINARY, 'bin/console', 'symsvel:module:migrations:compile', '--source=composer', '--workspace='.$workspace, '--execute', '--setup-initial', '--no-interaction'], $backend, $env);
command([PHP_BINARY, 'bin/console', 'symsvel:settings:sync', '--no-interaction'], $backend, $env);
file_put_contents($state, '{"schema":1,"status":"database_ready"}');
$admin = new Process([PHP_BINARY, 'bin/console', 'symsvel:admins:bootstrap:stdin', '--no-interaction'], $backend, $env, timeout: 60);
$admin->setInput('{"email":"dev@qualification.test","password":"Qualification-Only-2026!","language":"en"}');
$admin->mustRun();
command([PHP_BINARY, 'bin/console', 'symsvel:admins:bootstrap:verify', '--no-interaction'], $backend, $env);
file_put_contents($state, '{"schema":1,"status":"completed"}');
$closedBootstrap = new Process([PHP_BINARY, 'bin/console', 'symsvel:admins:bootstrap:verify', '--no-interaction'], $backend, $env, timeout: 60);
$closedBootstrap->disableOutput();
check($closedBootstrap->run() === 1, 'configured.closed_setup_bootstrap_guard');
verifyCompletedAdmin($backend, $env);

// The isolated Back assembly intentionally disables Flex recipes. Execute the
// same native Symfony auto-scripts without Flex's symfony-cmd adapter here.
$manifest = json_decode(file_get_contents($backend.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
check(($manifest['scripts']['auto-scripts']['cache:clear'] ?? null) === 'symfony-cmd'
    && ($manifest['scripts']['auto-scripts']['assets:install %PUBLIC_DIR%'] ?? null) === 'symfony-cmd',
    'configured.unexpected_native_auto_scripts');
$manifest['scripts']['auto-scripts'] = ['@php bin/console cache:clear --no-interaction', '@php bin/console assets:install public --no-interaction'];
$package = 'symsvel-qualification/transaction-probe';
$fixture = $workspace.'/transaction-probe';
mkdir($fixture, 0700);
file_put_contents($fixture.'/composer.json', json_encode(['name'=>$package,'version'=>'1.0.0','type'=>'library'], JSON_THROW_ON_ERROR));
file_put_contents($fixture.'/marker.txt', 'real Composer package');
array_unshift($manifest['repositories'], ['type'=>'path','url'=>$fixture,'options'=>['symlink'=>false]]);
// An actual Composer script, not a commandRunner callback. The failure is
// enabled only on the second require; all production classes stay intact.
$manifest['scripts']['post-update-cmd'][] = '@php scripts/qualification-late-failure.php';
file_put_contents($backend.'/composer.json', json_encode($manifest, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
file_put_contents($backend.'/scripts/qualification-late-failure.php', <<<'PHP'
<?php
if (getenv('SYMSVEL_QUALIFICATION_FAIL') !== '1') exit(0);
$backend = dirname(__DIR__);
if (!is_file($backend.'/vendor/symsvel-qualification/transaction-probe/marker.txt')) exit(91);
$db = new PDO('sqlite:'.$backend.'/recovery-qualification.sqlite');
$db->exec("UPDATE fixture SET value='late mutation'; CREATE TABLE qualification_added (id INTEGER)");
file_put_contents($backend.'/recovery-qualification.txt', 'late mutation');
file_put_contents($backend.'/vendor/symsvel-qualification/transaction-probe/marker.txt', 'late mutation');
file_put_contents(dirname($backend).'/.symsvel/qualification-script-ran', 'yes');
exit(92);
PHP);
$runner = new ComposerTransactionRunner();
$progress = static function (string $output): void { echo $output; };
$args = ['require', $package.':1.0.0', '--no-interaction', '--no-progress'];
$runner->run($backend, $args, $progress);
check(is_file($backend.'/vendor/'.$package.'/marker.txt'), 'configured.commit_missing_package');
$runner->run($backend, ['remove', $package, '--no-interaction', '--no-progress'], $progress);
check(!file_exists($backend.'/vendor/'.$package), 'configured.remove_left_package');

$manifests = [];
foreach (['composer.json','composer.lock','symfony.lock'] as $name) {
    $manifests[$name] = is_file($backend.'/'.$name) ? hash_file('sha256', $backend.'/'.$name) : null;
}
$receipt = file_get_contents($workspace.'/.symsvel/migrations.json');
$source = file_get_contents($backend.'/recovery-qualification.txt');
$integrity = WorkspaceSqliteIntegrity::fingerprint($database);
putenv('SYMSVEL_QUALIFICATION_FAIL=1');
$_ENV['SYMSVEL_QUALIFICATION_FAIL'] = $_SERVER['SYMSVEL_QUALIFICATION_FAIL'] = '1';
try {
    try {
        $runner->run($backend, $args, $progress);
        throw new LogicException('configured.failure_not_reported');
    } catch (\SymSvel\Tooling\Update\WorkspaceOperationException $error) {
        check(WorkspaceDiagnostic::reason($error) === 'rollback_restored', 'configured.rollback_not_certified');
    }
} finally {
    putenv('SYMSVEL_QUALIFICATION_FAIL');
    unset($_ENV['SYMSVEL_QUALIFICATION_FAIL'], $_SERVER['SYMSVEL_QUALIFICATION_FAIL']);
}
check(file_get_contents($workspace.'/.symsvel/qualification-script-ran') === 'yes', 'configured.late_script_not_reached');
unlink($workspace.'/.symsvel/qualification-script-ran');
foreach ($manifests as $name => $hash) {
    check((is_file($backend.'/'.$name) ? hash_file('sha256', $backend.'/'.$name) : null) === $hash, 'configured.manifest_rollback.'.$name);
}
check(!file_exists($backend.'/vendor/'.$package)
    && file_get_contents($workspace.'/.symsvel/migrations.json') === $receipt
    && file_get_contents($backend.'/recovery-qualification.txt') === $source
    && WorkspaceSqliteIntegrity::fingerprint($database) === $integrity
    && WorkspaceTransactionLock::interruptedTransaction($backend) === null,
    'configured.rollback_mismatch');
command([PHP_BINARY, $cli, 'recovery:status'], $workspace);
verifyCompletedAdmin($backend, $env);
echo "Configured native Back: real Composer require/remove, late post-update failure, verified rollback and CLI readiness passed.\n";
