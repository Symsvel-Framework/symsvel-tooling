<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Installation;

use SymSvel\Tooling\Process\NativeCommand;
use SymSvel\Tooling\Filesystem\NativeTreeRemoval;
use Symfony\Component\Process\Process;
use SymSvel\Tooling\Update\ComponentManifest;
use SymSvel\Tooling\Update\ComponentNativeSource;
use SymSvel\Tooling\Update\ProjectChannel;

final class ComponentInstaller
{
    private const REPOSITORIES = [
        'bo' => 'https://github.com/Symsvel-Framework/symsvel-bo.git',
        'app' => 'https://github.com/Symsvel-Framework/symsvel-app.git',
        'front' => 'https://github.com/Symsvel-Framework/symsvel-front.git',
    ];

    /** @param array<string, string>|null $repositories */
    public function __construct(private readonly ?array $repositories = null)
    {
    }

    /** @return list<string> */
    public function componentsForChoice(string $choice): array
    {
        return match ($choice) {
            '1' => ['bo'],
            '2' => ['bo', 'app'],
            '3' => ['bo', 'front'],
            '4' => ['bo', 'app', 'front'],
            default => throw new \InvalidArgumentException('Invalid component choice.'),
        };
    }

    /**
     * Installs selected components atomically. Existing paths are never modified.
     *
     * @param list<string> $components
     * @param null|callable(string):void $progress
     */
    public function install(string $projectDir, array $components, ?callable $progress = null, string $channel = ProjectChannel::STABLE): void
    {
        if (!in_array($channel, [ProjectChannel::STABLE, ProjectChannel::DEV], true)) {
            throw new \InvalidArgumentException('Invalid component channel.');
        }
        foreach ($components as $component) {
            if (!isset(($this->repositories ?? self::REPOSITORIES)[$component])) {
                throw new \InvalidArgumentException(sprintf('Unknown component: %s', $component));
            }
            $target = $projectDir.'/'.$component;
            if (file_exists($target) || is_link($target)) {
                throw new \RuntimeException(sprintf('Directory %s already exists. No files changed.', $target));
            }
        }

        $created = [];
        try {
            foreach ($components as $component) {
                $target = $projectDir.'/'.$component;
                if ($progress !== null) {
                    $progress($component);
                }
                $created[] = $target;
                $process = new Process(['git', 'clone', '--no-hardlinks', '--depth', '1', '--branch', $channel === ProjectChannel::DEV ? 'dev' : 'main', '--', ($this->repositories ?? self::REPOSITORIES)[$component], $target]);
                $process->setTimeout(300);
                $process->run();
                if (!$process->isSuccessful()) {
                    throw new \RuntimeException(trim($process->getErrorOutput()) ?: 'Git clone failed.');
                }
                $nativeFiles = (new ComponentNativeSource())->files($target);
                $revisionProcess = new Process(['git', 'rev-parse', 'HEAD'], $target);
                $revisionProcess->mustRun();
                $revision = trim($revisionProcess->getOutput());

                // The cloned Git repository belongs to the framework. The
                // consuming project must start with its own independent Git
                // history and remote, while provenance remains in the
                // ComponentManifest recorded below.
                $upstreamGit = $target.'/.git';
                if (!is_dir($upstreamGit) || is_link($upstreamGit)) {
                    throw new \RuntimeException('Invalid component Git metadata: '.$component);
                }
                NativeTreeRemoval::remove($upstreamGit);
                if (file_exists($upstreamGit) || is_link($upstreamGit)) {
                    throw new \RuntimeException('Unable to remove upstream Git directory: '.$component);
                }

                $commands = [['npm', 'ci']];
                if (getenv('SYMSVEL_DEFER_BUILDS') !== '1') {
                    $commands[] = ['npm', 'run', 'build'];
                }
                foreach ($commands as $command) {
                    $environment = $command === ['npm', 'run', 'build']
                        ? (new InterfaceApiOrigin())->publish($projectDir.'/backend', $component)['environment']
                        : [];
                    $step = new Process(NativeCommand::resolve($command), $target, $environment);
                    $step->setTimeout(600);
                    $step->run();
                    if (!$step->isSuccessful()) {
                        throw new \RuntimeException(sprintf(
                            '%s failed in %s: %s',
                            implode(' ', $command),
                            $component,
                            trim($step->getErrorOutput()) ?: trim($step->getOutput()),
                        ));
                    }
                }
                (new ComponentManifest($projectDir.'/backend'))->set($component, $revision, $nativeFiles);
            }
        } catch (\Throwable $exception) {
            foreach (array_reverse($created) as $path) {
                if (is_dir($path) && !is_link($path)) {
                    try {
                        NativeTreeRemoval::remove($path);
                    } catch (\Throwable $cleanup) {
                        throw new \RuntimeException('Installation interrupted; unable to clean up: '.$path.' : '.$cleanup->getMessage(), 0, $exception);
                    }
                }
            }
            throw $exception;
        }
    }
}
