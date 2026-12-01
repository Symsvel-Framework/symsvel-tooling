<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Module;

/** Reuses immutable compiled migrations during initial installation only. */
final class InitialSetupMigrationResolver
{
    /** @param array{module: string, name: string, path: string, sha256: string} $source
     * @return array{version: string, path: string, entries: array<string, array{sha256: string, doctrine: string}>, created: bool}
     */
    public function resolve(string $backend, array $source, ModuleMigrationCompiler $compiler): array
    {
        if (!preg_match('/^(Version[0-9]{14})\.php$/D', $source['name'])) {
            throw new \InvalidArgumentException('Invalid source migration version: '.$source['name']);
        }
        $directory = rtrim($backend, '/').'/migrations';
        if (is_link($directory)) {
            throw new \RuntimeException('Symlinked Doctrine directory refused.');
        }
        $path = $directory.'/'.$source['name'];
        if (file_exists($path) || is_link($path)) {
            return (new VersionedModuleMigrationReader())->read($backend, $source);
        }
        $migration = $compiler->compile($backend, [$source]);
        if ($migration === null) {
            throw new \RuntimeException('Empty migration compilation: '.$source['name']);
        }
        return [...$migration, 'created' => true];
    }
}
