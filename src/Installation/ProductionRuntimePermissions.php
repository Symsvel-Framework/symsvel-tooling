<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Installation;

use Symfony\Component\Process\Process;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;

/** Initial production runtime only. Never infer a hosting account from process names. */
final class ProductionRuntimePermissions
{
    /** Prepare the two ACL anchors before the first Composer cache compilation.
     * An explicit split account on Linux is supported; other hosting ACLs must
     * be provisioned by the host. Never change existing descendants or owners.
     */
    public function prepare(string $backend, ?string $httpUser = null): void
    {
        if (PHP_SAPI !== 'cli') {
            throw new \RuntimeException('runtime_permissions.cli_required');
        }
        $roots = $this->roots($backend);
        $cliUid = null;
        $httpUid = null;
        if ($httpUser !== null && $httpUser !== '') {
            if (PHP_OS_FAMILY !== 'Linux' || !function_exists('posix_geteuid') || !function_exists('posix_getpwnam')) {
                throw new \RuntimeException('runtime_permissions.host_acl_required');
            }
            $cliUid = posix_geteuid();
            $account = preg_match('/^[a-zA-Z_][a-zA-Z0-9_.-]*[$]?$/D', $httpUser)
                ? posix_getpwnam($httpUser) : false;
            if ($cliUid <= 0 || $account === false || $account['uid'] <= 0) {
                throw new \RuntimeException('runtime_permissions.invalid_account');
            }
            $httpUid = $account['uid'];
        }
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            throw new \RuntimeException('runtime_permissions.invalid_account');
        }

        // Validate both anchors before modifying either. Never touch other var
        // data, secrets, maintenance state, storage or HTTP configuration.
        foreach ($roots as $root) {
            $this->assertDirectory($root);
            if ($httpUid !== null && $httpUid !== $cliUid && is_dir($root)
                && (new \FilesystemIterator($root, \FilesystemIterator::SKIP_DOTS))->valid()) {
                throw new \RuntimeException('runtime_permissions.nonempty');
            }
        }
        $this->ensureDirectory($backend.'/var');
        foreach ($roots as $root) {
            $this->ensureDirectory($root);
        }
        if ($httpUid !== null && $httpUid !== $cliUid) {
            // Access ACLs for both accounts; default ACLs for their descendants.
            // No recursive chmod/chown, sudo, group guessing or world-write grant.
            $acl = sprintf('u:%d:rwx,d:u:%d:rwx,u:%d:rwx,d:u:%d:rwx', $cliUid, $cliUid, $httpUid, $httpUid);
            $process = new Process(['setfacl', '-m', $acl, '--', ...$roots]);
            $process->setTimeout(15);
            try {
                $process->run();
                if (!$process->isSuccessful()) {
                    throw new \RuntimeException('runtime_permissions.acl_failed');
                }
            } catch (\Throwable $error) {
                throw new \RuntimeException('runtime_permissions.acl_failed', 0, $error);
            }
        }
        $this->qualify($backend);
    }

    /** Exercise real creation, publication, readback and removal as current PHP.
     * Safe for native Setup HTTP; no permission mutation and no user inputs.
     */
    public function qualify(string $backend): void
    {
        foreach ($this->roots($backend) as $root) {
            $this->assertDirectory($root);
            if (!is_dir($root)) {
                throw new \RuntimeException('runtime_permissions.probe_failed');
            }
            $probe = $root.'/.symsvel-runtime-'.bin2hex(random_bytes(16));
            if (!@mkdir($probe, 0777)) {
                throw new \RuntimeException('runtime_permissions.probe_failed');
            }
            $file = $probe.'/probe';
            $published = $probe.'/published';
            try {
                $bytes = random_bytes(32);
                if (@file_put_contents($file, $bytes) !== strlen($bytes)
                    || !@rename($file, $published)
                    || @file_get_contents($published) !== $bytes) {
                    throw new \RuntimeException('runtime_permissions.probe_failed');
                }
            } finally {
                $clean = true;
                foreach ([$file, $published] as $entry) {
                    if ((file_exists($entry) || is_link($entry)) && !@unlink($entry)) {
                        $clean = false;
                    }
                }
                if (!@rmdir($probe) || !$clean) {
                    throw new \RuntimeException('runtime_permissions.cleanup_failed');
                }
            }
        }
    }

    public static function text(string $key, ?string $locale = null, array $parameters = []): string
    {
        $language = $locale ?? (getenv('LC_ALL') ?: (getenv('LC_MESSAGES') ?: (getenv('LANG') ?: 'en')));
        $translator = new Translator(preg_match('/^fr(?:$|[_\-.@])/i', $language) ? 'fr' : 'en');
        $translator->setFallbackLocales(['en']);
        $translator->addLoader('array', new ArrayLoader());
        foreach (['en', 'fr'] as $lang) {
            $translator->addResource('array', require dirname(__DIR__, 2).'/translations/runtime_permissions.'.$lang.'.php', $lang);
        }
        $translated = $translator->trans($key, $parameters);
        return $translated !== $key ? $translated : $translator->trans('runtime_permissions.failed');
    }

    /** @return list<string> */
    private function roots(string $backend): array
    {
        if (is_link($backend) || !is_dir($backend) || realpath($backend) === false) {
            throw new \RuntimeException('runtime_permissions.unsafe_path');
        }
        $this->assertDirectory($backend.'/var');
        return [$backend.'/var/cache', $backend.'/var/log'];
    }

    private function assertDirectory(string $path): void
    {
        if (is_link($path) || (file_exists($path) && !is_dir($path))) {
            throw new \RuntimeException('runtime_permissions.unsafe_path');
        }
    }

    private function ensureDirectory(string $path): void
    {
        if (!is_dir($path) && !@mkdir($path, 0755) && !is_dir($path)) {
            throw new \RuntimeException('runtime_permissions.create_failed');
        }
        $this->assertDirectory($path);
    }
}
