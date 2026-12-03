#!/usr/bin/env bash
# Real Linux identities, no project permission repair. CI fixture only.
set -euo pipefail
[[ "$(uname -s)" == Linux && "$(id -u)" != 0 && "$GITHUB_ACTIONS" == true ]]
root="$(cd "$(dirname "$0")/../.." && pwd -P)"
php_bin="$(command -v php)"
writer=www-data
[[ "$(id -u)" != "$(id -u "$writer")" ]]
fixture="$(mktemp -d /tmp/symsvel-storage-owner.XXXXXXXX)"
cleanup() {
    if [[ "$fixture" == /tmp/symsvel-storage-owner.* && -d "$fixture" ]]; then
        sudo -n rm -rf -- "$fixture"
    fi
}
trap cleanup EXIT
chmod 0711 "$fixture"
cp "$root/src/Installation/DocumentStorageProvisioner.php" "$fixture/Provisioner.php"
chmod 0644 "$fixture/Provisioner.php"
mkdir "$fixture/backend"
chmod 0755 "$fixture/backend"
cat > "$fixture/check.php" <<'PHP'
<?php
require __DIR__.'/Provisioner.php';
$provisioner = new \SymSvel\Tooling\Installation\DocumentStorageProvisioner();
$backend = __DIR__.'/backend';
$root = __DIR__.'/storage';
$action = $argv[1];
$expected = $argv[2] ?? '';
try {
    match ($action) {
        'setup' => $provisioner->prepareEnvironment($backend, '', false),
        'recovery' => $provisioner->qualifyExisting($backend, $root),
        default => throw new LogicException('Unknown test action'),
    };
} catch (RuntimeException $error) {
    if ($expected !== '' && $error->getMessage() === $expected) {
        echo $action.': '.$expected." correctly refused\n";
        exit(0);
    }
    throw $error;
}
if ($expected !== '') {
    throw new LogicException('Expected refusal not received: '.$expected);
}
echo $action.": qualified\n";
PHP
chmod 0644 "$fixture/check.php"
# Setup runs as the actual runtime identity. Only the fixture parent is
# transferred; the production provisioner never changes an owner.
sudo -n chown "$writer:$(id -gn "$writer")" "$fixture"
sudo -n -u "$writer" -- "$php_bin" "$fixture/check.php" setup
volume="$fixture/storage"
sudo -n -u "$writer" -- "$php_bin" "$fixture/check.php" recovery
sudo -n -u "$writer" -- sh -c 'printf "%s" "keep" > "$1/private/keep.txt"' sh "$volume"
deployer="$(id -un)"
# Deliberately grant a second writer in the disposable fixture, proving
# that even a successful physical write does not qualify the wrong owner.
sudo -n setfacl -m "u:$deployer:rwx" -- "$volume" "$volume/public" "$volume/private" "$volume/system"
[[ -w "$volume" && -w "$volume/private" ]]
"$php_bin" "$fixture/check.php" setup documents.provision.identity_mismatch
"$php_bin" "$fixture/check.php" recovery documents.provision.identity_mismatch
# The real owner must also refuse overly broad access masks.
sudo -n -u "$writer" -- "$php_bin" "$fixture/check.php" setup documents.provision.unsafe_permissions
sudo -n -u "$writer" -- "$php_bin" "$fixture/check.php" recovery documents.provision.unsafe_permissions
[[ "$(sudo -n cat "$volume/private/keep.txt")" == keep ]]
[[ "$(sudo -n find "$volume" -type f | wc -l)" == 1 ]]
# Revoke the fixture-only ACL, restore the original layout, requalify.
sudo -n setfacl -b -- "$volume" "$volume/public" "$volume/private" "$volume/system"
sudo -n chmod 0711 "$volume"
sudo -n chmod 0755 "$volume/public"
sudo -n chmod 0700 "$volume/private" "$volume/system"
sudo -n -u "$writer" -- "$php_bin" "$fixture/check.php" setup
sudo -n -u "$writer" -- "$php_bin" "$fixture/check.php" recovery
[[ "$(sudo -n cat "$volume/private/keep.txt")" == keep ]]
[[ "$(sudo -n find "$volume" -type f | wc -l)" == 1 ]]
printf '%s\n' 'Single POSIX document writer verified for real Setup and recovery probes.'
