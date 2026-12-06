<?php
declare(strict_types=1);
namespace SymSvel\Tooling\Module;

/** Validates outgoing foreign-key references without claiming foreign tables. */
final class ModuleForeignKeyGuard
{
    /** @param array<string, array{manifest: array<string, mixed>}> $modules */
    public function assertDeclaredTargets(object $schema, array $modules, string $slug): void
    {
        if (!isset($modules[$slug])) {
            throw new \DomainException('Unknown module: '.$slug);
        }
        $owners = [];
        foreach ($modules as $owner => $module) {
            $tables = $module['manifest']['tables'] ?? [];
            if (!is_array($tables) || !array_is_list($tables)) {
                throw new \DomainException('Invalid table declaration: '.$owner);
            }
            foreach ($tables as $name) {
                if (!is_string($name) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name) || isset($owners[$name])) {
                    throw new \DomainException('Invalid or multiply declared table: '.(string) $name);
                }
                $owners[$name] = $owner;
            }
        }
        foreach ($schema->getTables() as $table) {
            $source = $table->getName();
            if (($owners[$source] ?? null) !== $slug) {
                throw new \DomainException('Source table outside module: '.$source);
            }
            foreach ($table->getForeignKeys() as $foreignKey) {
                $target = $foreignKey->getForeignTableName();
                if (!isset($owners[$target])) {
                    throw new \DomainException('Foreign key to an undeclared table: '.$source.' -> '.$target);
                }
            }
        }
    }
}
