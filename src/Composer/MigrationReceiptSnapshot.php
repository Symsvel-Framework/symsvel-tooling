<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Composer;

/** Preserve the workspace-level migration receipt alongside the database checkpoint. */
final class MigrationReceiptSnapshot
{
    private ?string $hash = null;
    private ?int $mode = null;

    public function __construct(private readonly string $workspace, private readonly string $checkpoint)
    {
    }

    public function capture(): void
    {
        $path = $this->path();
        if (!file_exists($path)) {
            return;
        }
        $contents = file_get_contents($path);
        $mode = fileperms($path);
        if ($contents === false || $mode === false
            || file_put_contents($this->checkpoint.'/migration-receipts.json', $contents) === false
            || !chmod($this->checkpoint.'/migration-receipts.json', 0600)) {
            throw new \RuntimeException('Migration receipt checkpoint failed.');
        }
        $this->hash = hash('sha256', $contents);
        $this->mode = $mode & 0777;
    }

    /** Only after successful database restoration; preserve absence and exact original bytes. */
    public function restore(): void
    {
        $path = $this->path();
        if ($this->hash === null) {
            if (is_file($path) && !unlink($path)) {
                throw new \RuntimeException('Unable to restore absent migration receipts.');
            }
            return;
        }
        $backup = $this->checkpoint.'/migration-receipts.json';
        if (is_link($backup) || !is_file($backup) || hash_file('sha256', $backup) !== $this->hash) {
            throw new \RuntimeException('Invalid migration receipt checkpoint.');
        }
        if (!is_dir(dirname($path))) {
            throw new \RuntimeException('Migration receipt directory missing.');
        }
        $temporary = tempnam(dirname($path), '.receipt-rollback-');
        if ($temporary === false) {
            throw new \RuntimeException('Migration receipt restoration failed.');
        }
        try {
            if (!copy($backup, $temporary) || !chmod($temporary, $this->mode)
                || !rename($temporary, $path) || hash_file('sha256', $path) !== $this->hash) {
                throw new \RuntimeException('Migration receipt restoration failed.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private function path(): string
    {
        $directory = $this->workspace.'/.symsvel';
        $path = $directory.'/migrations.json';
        if (is_link($directory) || (file_exists($directory) && !is_dir($directory))
            || is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new \RuntimeException('Untrusted migration receipt path.');
        }
        return $path;
    }
}
