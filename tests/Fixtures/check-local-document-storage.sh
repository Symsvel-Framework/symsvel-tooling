#!/usr/bin/env bash
# Real local CLI and HTTP identities, only disposable fixture data.
set -euo pipefail
[[ "$(id -u)" != 0 && "$GITHUB_ACTIONS" == true ]]
root="$(cd "$(dirname "$0")/../.." && pwd -P)"
writer=www-data
if [[ "$(uname -s)" == Darwin ]]; then writer=_www; fi
uid="$(id -u "$writer")"
fixture="$(mktemp -d /tmp/symsvel-local-documents.XXXXXXXX)"
trap 'sudo -n rm -rf -- "$fixture"' EXIT
chmod 0755 "$fixture"
fixture="$(cd "$fixture" && pwd -P)"
mkdir -p "$fixture/backend" "$fixture/.symsvel" "$fixture/native"
chmod 0755 "$fixture/backend" "$fixture/native"
cp "$root/src/Installation/"{DocumentStorageProvisioner,LocalDocumentStorage,SetupState}.php "$fixture/native/"
chmod 0644 "$fixture/native/"*.php
printf '%s' '{"schema":1,"status":"pending"}' > "$fixture/.symsvel/setup.json"
cat > "$fixture/check.php" <<'PHP'
<?php
require __DIR__.'/native/SetupState.php';
require __DIR__.'/native/DocumentStorageProvisioner.php';
require __DIR__.'/native/LocalDocumentStorage.php';
$p = new \SymSvel\Tooling\Installation\DocumentStorageProvisioner();
$backend = __DIR__.'/backend';
$uid = (int) $argv[1];
$mode = $argv[2];
if ($mode === 'nonempty') {
    $storage = $p->provision($backend)['root'];
    file_put_contents($storage.'/private/keep.txt', 'preserved');
    try {
        (new \SymSvel\Tooling\Installation\LocalDocumentStorage())->prepare($backend, $uid, static fn () => null);
        throw new LogicException('Nonempty volume accepted');
    } catch (RuntimeException $error) {
        if ($error->getMessage() !== 'documents.provision.nonempty_handoff') throw $error;
    }
    if (file_get_contents($storage.'/private/keep.txt') !== 'preserved' || fileowner($storage) !== posix_geteuid()) exit(1);
    unlink($storage.'/private/keep.txt');
    exit(0);
}
(new \SymSvel\Tooling\Installation\LocalDocumentStorage())->prepare($backend, $uid, static fn () => null);
$env = $p->prepareQualifiedLocalEnvironment($backend, 'http://example.test/media/', $uid);
if ($env['STORAGE_PUBLIC_URL'] !== 'http://example.test/media' || $env['STORAGE_ROOT'] !== __DIR__.'/storage') exit(2);
$p->assertExpectedPosixWriter($backend, $uid);
PHP
php "$fixture/check.php" "$uid" nonempty
php "$fixture/check.php" "$uid" prepare
# Resume with an already qualified volume, without ownership repair.
sudo -n -u "$writer" -- touch "$fixture/storage/private/keep.txt"
php "$fixture/check.php" "$uid" prepare
sudo -n -u "$writer" -- test -f "$fixture/storage/private/keep.txt"
test ! -w "$fixture/storage/private"
if [[ "$(uname -s)" == Darwin ]]; then
    # Match the real Documents operator: private staging inode, chmod before
    # hard-link publication, nested protected directories. Check after resume.
    for space in public private system; do
        sudo -n -u "$writer" -- php -r '
            $root = $argv[1]; $space = $argv[2];
            $mode = $space === "public" ? 0755 : 0700;
            $dir = $root."/".$space."/nested/deep";
            if (!mkdir($dir, $mode, true)) exit(1);
            $stage = $root."/.fixture-".$space;
            $f = fopen($stage, "xb");
            if (!$f || !chmod($stage, 0600) || fwrite($f, "fixture-".$space) === false) exit(2);
            fclose($f);
            if (!chmod($stage, $space === "public" ? 0644 : 0600)
                || !link($stage, $dir."/document.txt") || !unlink($stage)) exit(3);
        ' "$fixture/storage" "$space"
        test -r "$fixture/storage/$space/nested/deep/document.txt"
        test "$(cat "$fixture/storage/$space/nested/deep/document.txt")" = "fixture-$space"
        test ! -w "$fixture/storage/$space/nested/deep"
        test ! -w "$fixture/storage/$space/nested/deep/document.txt"
        test ! -x "$fixture/storage/$space/nested/deep/document.txt"
        ls "$fixture/storage/$space/nested/deep" >/dev/null
    done
    php -r '
        $root = $argv[1];
        foreach (["" => 0711, "/private" => 0700, "/system" => 0700, "/public" => 0755] as $path => $mode) {
            if ((fileperms($root.$path) & 0777) !== $mode) exit(1);
        }
        foreach (["private", "system"] as $space) {
            if ((fileperms($root."/".$space."/nested/deep/document.txt") & 0777) !== 0600) exit(2);
        }
    ' "$fixture/storage"
    echo 'macOS developer can inspect actual hard-linked documents without writing.'
fi
printf '%s\n' 'Local document handoff and real writer probe qualified.'
