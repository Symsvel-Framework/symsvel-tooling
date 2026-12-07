<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Module;

use SymSvel\Tooling\Process\PhpCliExecutableResolver;
use Symfony\Component\Process\Process;

/**
 * Runs Doctrine migrations in dependency order and compensates completed steps
 * in reverse order if a later step fails.
 */
final class ModuleMigrationExecutor
{
    /**
     * @param list<array{version: string, path: string, entries: array<string, array{sha256: string, doctrine: string}>, created?: bool}> $compiled
     * @param array<string, array{sha256: string, doctrine: string}> $registered
     */
    public function install(string $backend, string $workspace, array $compiled, array $registered, ModuleMigrationRegistry $registry): void
    {
        $completed = [];
        $inFlight = null;
        $rolledBack = [];
        $journal = rtrim($workspace, '/').'/.symsvel/migration-recovery.json';
        if (is_link(dirname($journal))) {
            throw new \RuntimeException('Recovery directory cannot be a symlink.');
        }
        if (file_exists($journal) || is_link($journal)) {
            throw new \RuntimeException('Pending migration recovery: '.$journal);
        }
        $directory = dirname($journal);
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException('Recovery directory inaccessible.');
        }
        $this->journal($journal, 'running', $compiled, $completed, null, $rolledBack);
        try {
            foreach ($compiled as $migration) {
                $inFlight = $migration['version'];
                $this->journal($journal, 'running', $compiled, $completed, $inFlight, $rolledBack);
                $this->execute($backend, $migration['version'], 'up');
                $completed[] = $migration;
                $inFlight = null;
                $this->journal($journal, 'running', $compiled, $completed, null);
            }
            $next = $registered;
            foreach ($completed as $migration) {
                $next = array_merge($next, $migration['entries']);
            }
            $registry->write($workspace, $next);
            // The receipts are the commit boundary. Never compensate a committed batch.
            if (!unlink($journal)) {
                throw new \RuntimeException('Migrations committed, but recovery journal cleanup failed: '.$journal);
            }
        } catch (\Throwable $failure) {
            if (isset($next) && $registry->read($workspace) === $next) {
                throw new \RuntimeException('Migrations committed; journal cleanup required before new operations: '.$journal, 0, $failure);
            }
            $this->journal($journal, 'recovering', $compiled, $completed, $inFlight, $rolledBack);
            $errors = [];
            foreach (array_reverse($completed) as $migration) {
                try {
                    $this->execute($backend, $migration['version'], 'down');
                    $rolledBack[] = $migration['version'];
                    $this->journal($journal, 'recovering', $compiled, $completed, $inFlight, $rolledBack);
                } catch (\Throwable $rollbackFailure) {
                    $errors[] = $migration['version'].': '.$rollbackFailure->getMessage();
                }
            }
            if ($inFlight !== null) {
                $errors[] = 'Interrupted migration '.$inFlight.': SQL state requires verification (potentially non-transactional DDL).';
            }
            if ($errors !== []) {
                throw new \RuntimeException('Installation failed: '.$failure->getMessage().'. Manual recovery required, incomplete rollback : '.implode('; ', $errors), 0, $failure);
            }
            foreach ($compiled as $migration) {
                if (($migration['created'] ?? true) && is_file($migration['path'])) {
                    unlink($migration['path']);
                }
            }
            unlink($journal);
            throw new \RuntimeException('Installation cancelled and executed migrations rolled back: '.$failure->getMessage(), 0, $failure);
        }
    }

    /**
     * @param list<array{version: string, path: string, entries: array<string, array{sha256: string, doctrine: string}>}> $compiled
     * @param list<array{version: string, path: string, entries: array<string, array{sha256: string, doctrine: string}>}> $completed
     */
    private function journal(string $path, string $state, array $compiled, array $completed, ?string $inFlight, array $rolledBack = []): void
    {
        $payload = json_encode([
            'schema' => 1,
            'state' => $state,
            'planned' => array_column($compiled, 'version'),
            'completed' => array_column($completed, 'version'),
            'rolled_back' => $rolledBack,
            'in_flight' => $inFlight,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $temporary = tempnam(dirname($path), '.recovery-');
        if ($temporary === false) {
            throw new \RuntimeException('Unable to create recovery journal.');
        }
        try {
            if (file_put_contents($temporary, $payload."\n") === false || !rename($temporary, $path)) {
                throw new \RuntimeException('Unable to publish recovery journal.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    public function execute(string $backend, string $version, string $direction, array $environment = []): void
    {
        if (!in_array($direction, ['up', 'down'], true)) {
            throw new \InvalidArgumentException('Invalid Doctrine direction.');
        }
        $process = new Process(
            [PhpCliExecutableResolver::resolve(), 'bin/console', 'doctrine:migrations:execute', $version, '--'.$direction, '--no-interaction'],
            $backend,
            $environment,
        );
        $process->run();
        if (!$process->isSuccessful()) {
            throw new \RuntimeException('Doctrine '.$direction.' '.$version.' : '.trim($process->getErrorOutput().' '.$process->getOutput()));
        }
    }
}
