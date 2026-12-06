<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Module;

/**
 * Writes a new, immutable module migration source. Never compiles or executes it.
 */
final class ModuleMigrationSourceWriter
{
    public function write(string $modulePath, string $source, ?\DateTimeImmutable $now = null): string
    {
        $root = realpath($modulePath);
        if ($root === false || !is_dir($root) || is_link($modulePath)) {
            throw new \InvalidArgumentException('Invalid module directory.');
        }
        $directory = $root.'/Migration';
        if (is_link($directory)) {
            throw new \DomainException('Symlinked Migration directory refused.');
        }
        if (!is_dir($directory) && !mkdir($directory, 0775) && !is_dir($directory)) {
            throw new \RuntimeException('Unable to create Migration directory.');
        }
        if (!is_dir($directory) || is_link($directory)) {
            throw new \DomainException('Invalid Migration directory.');
        }

        $version = 'Version'.($now ?? new \DateTimeImmutable())->format('YmdHis');
        $path = $directory.'/'.$version.'.php';
        // Exclusive creation prevents overwriting any prior migration, even
        // when two generators happen to choose the same timestamp.
        $handle = @fopen($path, 'x');
        if ($handle === false) {
            throw new \RuntimeException('Migration already exists or file inaccessible: '.$path);
        }
        try {
            $length = strlen($source);
            $written = 0;
            while ($written < $length) {
                $count = fwrite($handle, substr($source, $written));
                if ($count === false || $count === 0) {
                    throw new \RuntimeException('Incomplete migration write: '.$path);
                }
                $written += $count;
            }
        } catch (\Throwable $exception) {
            fclose($handle);
            unlink($path);
            throw $exception;
        }
        fclose($handle);

        return $path;
    }
}
