<?php

declare(strict_types=1);

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;
use SymSvel\Tooling\Update\WorkspaceTransactionLock;
use SymSvel\Tooling\Update\WorkspaceTransactionLockException;

require dirname(__DIR__, 2).'/vendor/autoload.php';

function check(bool $ok, string $reason): void
{
    if (!$ok) throw new LogicException($reason);
}

check(PHP_OS_FAMILY === 'Linux' && getenv('GITHUB_ACTIONS') === 'true'
    && getenv('RUNNER_ENVIRONMENT') === 'github-hosted' && function_exists('posix_kill'), 'descendant.isolated_ci_required');

if (($argv[1] ?? '') === 'owner') {
    $root = realpath($argv[2] ?? '');
    check($argc === 3 && $root !== false && dirname($root) === realpath(sys_get_temp_dir())
        && preg_match('/^symsvel-descendant-[a-f0-9]{16}$/D', basename($root)) === 1
        && is_dir($root.'/backend') && !file_exists($root.'/ready'), 'descendant.invalid_fixture');
    WorkspaceTransactionLock::run($root.'/backend', static function () use ($root): void {
        $source = <<<'PHP'
$root = $argv[1];
file_put_contents($root.'/ready', (string) getmypid());
$deadline = microtime(true) + 60;
while (!is_file($root.'/release') && microtime(true) < $deadline) usleep(10000);
if (is_file($root.'/release')) file_put_contents($root.'/backend/descendant.txt', 'write after coordinator death');
PHP;
        $writer = new Process([PHP_BINARY, '-r', $source, '--', $root], $root, timeout: 65);
        $writer->mustRun();
    });
    throw new LogicException('descendant.owner_not_interrupted');
}

check($argc === 1, 'descendant.invalid_invocation');
$root = sys_get_temp_dir().'/symsvel-descendant-'.bin2hex(random_bytes(8));
$backend = $root.'/backend';
$owner = null;
$pid = null;
function live(int $pid): bool
{
    $status = @file_get_contents('/proc/'.$pid.'/status');
    return is_string($status) && !preg_match('/^State:\s+Z\b/m', $status);
}
try {
    mkdir($backend, 0700, true);
    $owner = new Process([PHP_BINARY, __FILE__, 'owner', $root], $root, timeout: 80);
    $owner->start();
    $deadline = microtime(true) + 20;
    do {
        $ready = @file_get_contents($root.'/ready');
        if (is_string($ready) && ctype_digit($ready) && (int) $ready > 1) {
            $status = @file_get_contents('/proc/'.$ready.'/status');
            if (is_string($status) && preg_match('/^PPid:\s+'.(int) $owner->getPid().'\s*$/m', $status)) {
                $pid = (int) $ready;
                break;
            }
        }
        if (!$owner->isRunning()) break;
        usleep(10000);
    } while (microtime(true) < $deadline);
    check($pid !== null && live($pid), 'descendant.writer_not_started');
    $marker = $root.'/.symsvel/development-transaction.lock';
    $bytes = file_get_contents($marker);
    check(preg_match('/^active:([a-f0-9]{32})\n$/D', $bytes, $match) === 1, 'descendant.marker_missing');
    $owner->signal(9);
    try { $owner->wait(); } catch (ProcessSignaledException) {}
    check(!$owner->isRunning() && live($pid), 'descendant.writer_did_not_survive');
    try {
        WorkspaceTransactionLock::run($backend, static function (): void {
            throw new LogicException('descendant.unexpected_mutation');
        });
        throw new LogicException('descendant.guard_ignored');
    } catch (WorkspaceTransactionLockException $error) {
        check(in_array($error->reason, ['busy', 'interrupted'], true), 'descendant.wrong_refusal');
    }
    check(file_get_contents($marker) === $bytes, 'descendant.marker_changed');
    file_put_contents($root.'/release', '');
    $deadline = microtime(true) + 15;
    while (live($pid) && microtime(true) < $deadline) usleep(10000);
    check(!live($pid), 'descendant.writer_not_stopped');
    $pid = null;
    check(file_get_contents($backend.'/descendant.txt') === 'write after coordinator death'
        && WorkspaceTransactionLock::interruptedTransaction($backend) === $match[1], 'descendant.late_write_or_marker_missing');
    // Simulate real manual recovery only after the writer is gone.
    unlink($backend.'/descendant.txt');
    WorkspaceTransactionLock::acknowledge($backend, $match[1], true, true);
    check(is_file($marker) && file_get_contents($marker) === '', 'descendant.acknowledgement_failed');
    WorkspaceTransactionLock::run($backend, static function (): void {});
    echo "Surviving descendant performed a late write; new transaction refused until verified operator recovery.\n";
} finally {
    if ($owner !== null && $owner->isRunning()) $owner->stop(0, 9);
    if ($pid !== null && live($pid)) @posix_kill($pid, 9);
    (new Filesystem())->remove($root);
}
