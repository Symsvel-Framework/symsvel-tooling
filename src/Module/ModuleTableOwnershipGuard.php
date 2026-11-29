<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Module;

/**
 * Check ownership declarations across all discovered modules before generating
 * any schema operation. Ownership is explicit, never inferred from ORM names.
 */
final class ModuleTableOwnershipGuard
{
    /**
     * @param array<string, array{manifest: array<string, mixed>}> $modules
     * @param list<string> $targetTables
     */
    public function assertExclusive(array $modules, string $slug, array $targetTables): void
    {
        if (!isset($modules[$slug])) {
            throw new \DomainException('Module missing from registry: '.$slug);
        }

        $owners = [];
        foreach ($modules as $moduleSlug => $module) {
            $tables = $module['manifest']['tables'] ?? [];
            if (!is_array($tables) || !array_is_list($tables)) {
                throw new \DomainException('Invalid table declaration: '.$moduleSlug);
            }
            foreach ($tables as $table) {
                if (!is_string($table) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table)) {
                    throw new \DomainException('Invalid table name: '.$moduleSlug);
                }
                if (isset($owners[$table])) {
                    throw new \DomainException(sprintf(
                        'Table %s declared by multiple modules: %s and %s.',
                        $table,
                        $owners[$table],
                        $moduleSlug,
                    ));
                }
                $owners[$table] = $moduleSlug;
            }
        }

        foreach ($targetTables as $table) {
            if (($owners[$table] ?? null) !== $slug) {
                throw new \DomainException('ORM table not exclusively assigned to module '.$slug.' : '.$table);
            }
        }
    }
}
