#!/usr/bin/env bash
# Isolated Linux CI fixture, actual deploy and PHP accounts.
set -euo pipefail
[[ "$(uname -s)" == Linux && "$(id -u)" != 0 && "$GITHUB_ACTIONS" == true ]]
root="$(cd "$(dirname "$0")/../.." && pwd -P)"
php_bin="$(command -v php)"
writer=www-data
[[ "$(id -u)" != "$(id -u "$writer")" ]]
fixture="$(mktemp -d /tmp/symsvel-recovery-locks.XXXXXXXX)"
child=''
cleanup() {
    if [[ -n "$child" ]]; then kill "$child" 2>/dev/null || true; wait "$child" 2>/dev/null || true; fi
    if [[ "$fixture" == /tmp/symsvel-recovery-locks.* && -d "$fixture" ]]; then
        sudo -n rm -rf -- "$fixture"
    fi
}
trap cleanup EXIT
chmod 0755 "$fixture"
mkdir "$fixture/.symsvel" "$fixture/backend" "$fixture/backend/.git" "$fixture/scratch"
chmod 0755 "$fixture/.symsvel" "$fixture/backend"
chmod 0711 "$fixture/backend/.git"
# Set the fixture permissions while still owning the directory.
chmod 0700 "$fixture/scratch"
sudo -n chown "$writer:$(id -gn "$writer")" "$fixture/scratch"
cp "$root/src/Installation/SetupState.php" "$root/src/Installation/TechnicalMaintenanceState.php" "$fixture/"
chmod 0644 "$fixture/"*.php
printf '%s' '{"schema":1,"status":"completed"}' > "$fixture/.symsvel/setup.json"
touch "$fixture/.symsvel/maintenance-requests.lock" "$fixture/.symsvel/maintenance-state.lock"
chmod 0644 "$fixture/.symsvel/"*
cat > "$fixture/check.php" <<'PHP'
<?php
require __DIR__.'/SetupState.php';
require __DIR__.'/TechnicalMaintenanceState.php';
$state = new \SymSvel\Tooling\Installation\TechnicalMaintenanceState();
$revision = str_repeat('a', 40);
$dir = __DIR__.'/.symsvel';
$mode = $argv[1];
$expected = $argv[2] ?? '';
function ensure(bool $condition, string $message): void {
    if (!$condition) throw new LogicException($message);
}
try {
    if ($mode === 'recover') {
        ensure(!is_writable($dir), 'Recovery account can write transition directory.');
        ensure(!is_writable($dir.'/maintenance-state.lock'), 'Recovery account can write transition lock.');
        $state->withQuiescedRequests(__DIR__, true, static function () use ($dir): void {
            ensure(!file_exists($dir.'/maintenance.json'), 'Unexpected delivery marker.');
            if ($GLOBALS['argc'] === 4 && $GLOBALS['argv'][3] === 'hold') {
                file_put_contents(__DIR__.'/scratch/ready', 'ready');
                $deadline = hrtime(true) + 10_000_000_000;
                while (!file_exists(__DIR__.'/scratch/release')) {
                    if (hrtime(true) >= $deadline) throw new RuntimeException('Fixture hold timed out.');
                    usleep(20000);
                    clearstatcache();
                }
            }
        }, 0);
    } elseif ($mode === 'enter') {
        $state->enter(__DIR__, $revision);
    } elseif ($mode === 'deliver') {
        $state->deliver(__DIR__, $revision, static fn (): bool => true, 0);
    } elseif ($mode === 'request') {
        $lock = fopen($dir.'/maintenance-requests.lock', 'rb');
        if (!flock($lock, LOCK_SH | LOCK_NB)) throw new RuntimeException('request_blocked');
        fclose($lock);
    } else {
        throw new LogicException('Unknown test mode.');
    }
} catch (RuntimeException|DomainException $error) {
    if ($expected !== '' && $error->getMessage() === $expected) {
        echo $mode.': '.$expected." correctly refused\n";
        exit(0);
    }
    throw $error;
}
ensure($expected === '', 'Expected refusal not received: '.$expected);
echo $mode.": qualified\n";
PHP
chmod 0644 "$fixture/check.php"
run_writer() { sudo -n -u "$writer" -- "$php_bin" "$fixture/check.php" "$@"; }
run_deployer() { "$php_bin" "$fixture/check.php" "$@"; }
manifest() { stat -c '%i %u %g %a %s' "$fixture/.symsvel/maintenance-state.lock" "$fixture/.symsvel/maintenance-requests.lock"; }
before="$(manifest)"
run_writer recover
run_writer request
# Recovery has acquired exclusive locks under the runtime account.
run_writer recover '' hold &
child=$!
for attempt in $(seq 1 100); do
    if sudo -n test -f "$fixture/scratch/ready"; then break; fi
    sleep 0.05
done
sudo -n test -f "$fixture/scratch/ready"
run_deployer enter 'Another maintenance state transition is running.'
run_writer request request_blocked
[[ ! -e "$fixture/.symsvel/maintenance.json" ]]
sudo -n -u "$writer" -- touch "$fixture/scratch/release"
wait "$child"
child=''
run_writer request
# Actual delivery can still acquire both existing locks and release its own marker.
run_deployer enter
run_writer recover documents.recovery.delivery_active
run_deployer deliver
[[ ! -e "$fixture/.symsvel/maintenance.json" ]]
# Exact pending release and inaccessible Git state fail closed.
printf '%040d\n' 0 > "$fixture/backend/.git/symsvel-deploy.pending"
chmod 0600 "$fixture/backend/.git/symsvel-deploy.pending"
run_writer recover documents.recovery.delivery_active
rm "$fixture/backend/.git/symsvel-deploy.pending"
chmod 0700 "$fixture/backend/.git"
run_writer recover documents.recovery.delivery_state_unavailable
chmod 0711 "$fixture/backend/.git"
chmod 0600 "$fixture/.symsvel/maintenance-state.lock"
run_writer recover documents.recovery.transition_lock_unreadable
chmod 0644 "$fixture/.symsvel/maintenance-state.lock"
run_writer recover
[[ "$(manifest)" == "$before" ]]
printf '%s\n' 'Distinct runtime/deploy identities share stable native locks without granting runtime control-directory write access.'
