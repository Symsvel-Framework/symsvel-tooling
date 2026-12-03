<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Module;

/**
 * Prepare a module-only schema comparison. Never compare the entire database
 * against a schema generated from a subset of ORM entities.
 */
final class ModuleSchemaScope
{
    /**
     * @param array{manifest: array<string, mixed>} $module
     * @return array{before: object, after: object, tables: list<string>}
     */
    public function restrict(object $databaseSchema, object $desiredSchema, array $module): array
    {
        $owned = $module['manifest']['tables'] ?? null;
        if (!is_array($owned) || !array_is_list($owned) || $owned === []) {
            throw new \DomainException('Explicitly declare module tables in module.json before generation.');
        }
        $lookup = [];
        foreach ($owned as $name) {
            if (!is_string($name) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name) || isset($lookup[$name])) {
                throw new \DomainException('Invalid or duplicate table declaration.');
            }
            $lookup[$name] = true;
        }
        $manual = array_fill_keys(ModuleManifest::manualTables($module['manifest']), true);
        foreach ($desiredSchema->getTables() as $table) {
            if (!isset($lookup[$table->getName()])) {
                throw new \DomainException('ORM table not declared by this module: '.$table->getName());
            }
            if (isset($manual[$table->getName()])) {
                throw new \DomainException('Manual table also mapped by ORM: '.$table->getName());
            }
        }

        // Manual tables retain module ownership but never participate in an
        // ORM diff. Missing ORM-managed tables still mean intentional removal.
        $targetNames = array_diff_key($lookup, $manual);
        $before = clone $databaseSchema;
        foreach ($before->getTables() as $table) {
            if (!isset($targetNames[$table->getName()])) {
                $before->dropTable($table->getName());
            }
        }
        $after = clone $desiredSchema;
        // PostgreSQL namespaces are infrastructure, not module-owned objects.
        // Preserve existing namespaces in the scoped target so the comparator
        // cannot interpret a module-only diff as DROP SCHEMA public.
        if (method_exists($before, 'getNamespaces') && method_exists($after, 'getNamespaces')
            && method_exists($after, 'hasNamespace') && method_exists($after, 'createNamespace')) {
            foreach ($before->getNamespaces() as $namespace) {
                if (!$after->hasNamespace($namespace)) {
                    $after->createNamespace($namespace);
                }
            }
        }
        $tables = array_keys($targetNames);
        sort($tables, SORT_STRING);

        return ['before' => $before, 'after' => $after, 'tables' => $tables];
    }
}
