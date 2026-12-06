<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Module;

final class ModuleManifest
{
    public function read(string $directory): array
    {
        $path = rtrim($directory, '/').'/module.json';
        if (!is_file($path) || is_link($path)) {
            throw new \RuntimeException('Manifest not found: '.$path);
        }
        try {
            $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException('Invalid JSON.', 0, $e);
        }
        if (!is_array($data) || ($data['schema'] ?? null) !== 1 || !is_string($data['name'] ?? null)
            || !preg_match('/^[A-Z][A-Za-z0-9]*$/', $data['name'])) {
            throw new \InvalidArgumentException('Invalid SymSvel v1 contract.');
        }
        foreach (['components' => ['back', 'bo', 'app', 'front'], 'documentation' => ['dev', 'admin', 'user']] as $field => $allowed) {
            $entries = $data[$field] ?? null;
            $required = $field === 'components' ? 'back' : 'dev';
            if (!is_array($entries) || array_is_list($entries) || !isset($entries[$required])) {
                throw new \InvalidArgumentException($field.' must include '.$required.'.');
            }
            foreach ($entries as $key => $relative) {
                $expected = $field === 'components' ? $key : 'docs/'.$key;
                if (!in_array($key, $allowed, true) || $relative !== $expected
                    || !is_dir($directory.'/'.$expected) || is_link($directory.'/'.$expected)) {
                    throw new \InvalidArgumentException('Scope '.$field.' invalid: '.$key);
                }
            }
        }
        if (!is_array($data['dependencies'] ?? null) || !is_array($data['extensions'] ?? null)) {
            throw new \InvalidArgumentException('Invalid dependencies or extensions.');
        }

        if (array_key_exists('tables', $data)) {
            if (!is_array($data['tables']) || !array_is_list($data['tables'])) {
                throw new \InvalidArgumentException('Invalid table list.');
            }
            $seen = [];
            foreach ($data['tables'] as $table) {
                if (!is_string($table) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table) || isset($seen[$table])) {
                    throw new \InvalidArgumentException('Invalid or duplicate declared table.');
                }
                $seen[$table] = true;
            }
        }

        if (array_key_exists('manualTables', $data)) {
            self::manualTables($data);
        }

        return $data;
    }

    /** @return list<string> Tables owned by the module but managed through explicit migrations. */
    public static function manualTables(array $manifest): array
    {
        if (!array_key_exists('manualTables', $manifest)) {
            return [];
        }
        $tables = $manifest['tables'] ?? null;
        $manual = $manifest['manualTables'];
        if (!is_array($tables) || !array_is_list($tables) || !is_array($manual) || !array_is_list($manual)) {
            throw new \InvalidArgumentException('Invalid manual table list.');
        }
        $seen = [];
        foreach ($manual as $table) {
            if (!is_string($table) || !in_array($table, $tables, true) || isset($seen[$table])) {
                throw new \InvalidArgumentException('Invalid, duplicate or unowned manual table.');
            }
            $seen[$table] = true;
        }

        return $manual;
    }
}
