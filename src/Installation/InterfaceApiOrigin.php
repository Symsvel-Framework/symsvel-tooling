<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Installation;

use Symfony\Component\Dotenv\Dotenv;

/** Project-owned public API origin, published to Vite without exporting Back secrets. */
final class InterfaceApiOrigin
{
    /** @return array{changed: bool, environment: array<string, string>} */
    public function publish(string $backend, string $component): array
    {
        if (!in_array($component, ['bo', 'app', 'front'], true)) {
            throw new \InvalidArgumentException('interfaces.api_origin.invalid_scope');
        }
        $source = $backend.'/.env.local';
        if (is_link($source) || (file_exists($source) && !is_file($source))) {
            throw new \RuntimeException('interfaces.api_origin.invalid_source');
        }
        $dotenv = new Dotenv();
        $origin = is_file($source)
            ? ($dotenv->parse((string) file_get_contents($source), $source)['SYMSVEL_BACK_ORIGIN'] ?? '')
            : '';
        // Older workspaces and pre-Setup fixtures have no explicit mapping.
        // Leave their configuration untouched; never infer a new hostname.
        if ($origin === '') {
            return ['changed' => false, 'environment' => []];
        }
        if (!preg_match('~\Ahttps?://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?\z~D', $origin)
            || filter_var($origin, FILTER_VALIDATE_URL) === false
            || (($port = parse_url($origin, PHP_URL_PORT)) !== null && ($port < 1 || $port > 65535))) {
            throw new \RuntimeException('interfaces.api_origin.invalid_origin');
        }
        $directory = dirname($backend).'/'.$component;
        $target = $directory.'/.env.local';
        if (is_link($directory) || !is_dir($directory) || is_link($target)
            || (file_exists($target) && !is_file($target))) {
            throw new \RuntimeException('interfaces.api_origin.invalid_target');
        }
        $old = is_file($target) ? file_get_contents($target) : '';
        if ($old === false) {
            throw new \RuntimeException('interfaces.api_origin.invalid_target');
        }
        $before = $dotenv->parse($old, $target);
        $environment = ['PUBLIC_API_URL' => $origin];
        if (($before['PUBLIC_API_URL'] ?? null) === $origin) {
            return ['changed' => false, 'environment' => $environment];
        }
        // Replace only the owned single-line assignment. Refuse ambiguous
        // multiline or interpolated local configuration rather than corrupt it.
        $next = preg_replace('/^[ \t]*(?:export[ \t]+)?PUBLIC_API_URL[ \t]*=[^\r\n]*(?:\r?\n|$)/m', '', $old);
        if (!is_string($next)) {
            throw new \RuntimeException('interfaces.api_origin.invalid_target');
        }
        $next = rtrim($next, "\r\n").($next === '' ? '' : "\n").'PUBLIC_API_URL='.$origin."\n";
        $after = $dotenv->parse($next, $target);
        unset($before['PUBLIC_API_URL'], $after['PUBLIC_API_URL']);
        if ($before !== $after) {
            throw new \RuntimeException('interfaces.api_origin.conflicting_target');
        }
        $temporary = tempnam($directory, '.api-origin-');
        if ($temporary === false) {
            throw new \RuntimeException('interfaces.api_origin.write_failed');
        }
        try {
            $mode = is_file($target) ? fileperms($target) : 0644;
            if ($mode === false || !chmod($temporary, $mode & 0777)
                || file_put_contents($temporary, $next) === false || !rename($temporary, $target)) {
                throw new \RuntimeException('interfaces.api_origin.write_failed');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
        return ['changed' => true, 'environment' => $environment];
    }
}
