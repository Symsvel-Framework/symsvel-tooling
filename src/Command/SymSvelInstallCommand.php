<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Command;

use SymSvel\Tooling\Installation\ComponentInstaller;
use SymSvel\Tooling\Installation\DevDocumentationBuilder;
use SymSvel\Tooling\Installation\WorkspaceInitializer;
use SymSvel\Tooling\Update\ProjectChannel;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsCommand(name: 'symsvel:install', description: 'Install the SymSvel SvelteKit interfaces')]
final class SymSvelInstallCommand extends Command
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
        private readonly ComponentInstaller $installer = new ComponentInstaller(),
        private readonly DevDocumentationBuilder $docsBuilder = new DevDocumentationBuilder(),
        private readonly ?TranslatorInterface $translator = null,
        #[Autowire('%kernel.default_locale%')] private readonly string $locale = 'en',
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('components', null, InputOption::VALUE_REQUIRED, 'Interfaces to install: bo, app, front or all');
    }

    private function resolveWorkspaceRoot(): string
    {
        // Symfony lives in backend/; the interfaces belong to its parent workspace.
        // Refuse ambiguous layouts instead of silently installing beside Symfony files.
        if (basename(rtrim($this->projectDir, '/')) !== 'backend') {
            throw new \RuntimeException('The Symfony backend must be in the project backend/ directory.');
        }

        $root = dirname($this->projectDir);
        if (!is_file($this->projectDir.'/composer.json') || !is_dir($root)) {
            throw new \RuntimeException('Invalid SymSvel workspace: backend/composer.json not found.');
        }

        return $root;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $explicit = $input->getOption('components');
        if ($explicit !== null && !in_array($explicit, ['bo', 'app', 'front', 'all'], true)) {
            $io->error('Invalid --components value. Choose bo, app, front or all.');
            return Command::INVALID;
        }
        if ($explicit === null && !$input->isInteractive()) {
            $io->error('In non-interactive mode, specify --components=bo|app|front|all.');
            return Command::INVALID;
        }

        $choices = [
            '1' => 'BO only',
            '2' => 'App',
            '3' => 'Front',
            '4' => 'App + Front',
        ];
        if ($explicit !== null) {
            $choice = ['bo' => '1', 'app' => '2', 'front' => '3', 'all' => '4'][$explicit];
        } else {
            $question = new ChoiceQuestion('Which components do you want to install?', $choices, '1');
            $question->setErrorMessage('Invalid choice: %s');
            $selected = $this->getHelper('question')->ask($input, $output, $question);
            $choice = array_search($selected, $choices, true);
        }

        try {
            $components = $this->installer->componentsForChoice((string) $choice);
            $root = $this->resolveWorkspaceRoot();
            $existing = array_values(array_filter($components, static fn (string $component): bool => file_exists($root.'/'.$component) || is_link($root.'/'.$component)));
            if ($existing !== [] && count($existing) !== count($components)) {
                throw new \RuntimeException('Partial installation detected: no existing component will be overwritten.');
            }
            if ($existing === []) {
                $this->installer->install(
                    $root,
                    $components,
                    static function (string $component) use ($io): void {
                        $io->text(sprintf('Installing %s...', $component));
                    },
                    ProjectChannel::read($this->projectDir),
                );
            } else {
                $io->text('Interfaces already exist: skipping npm installation and cloning.');
            }
            $io->text('Initializing documentation (dev/admin/user) and secrets...');
            (new WorkspaceInitializer())->initialize($root);
            $io->text('Building local developer documentation (MkDocs)...');
            $this->docsBuilder->build($root);
        } catch (\Throwable $exception) {
            $message = $exception->getMessage();
            if ($this->translator !== null && str_starts_with($message, 'documents.recovery.')) {
                $messages = new DocumentRecoveryMessages($this->translator);
                $message = $messages->errorMessage($exception, $messages->normalizeLocale($this->locale));
            }
            $io->error($message);
            return Command::FAILURE;
        }

        $io->success('Interfaces installed: '.implode(', ', $components));
        $python = PHP_OS_FAMILY === 'Windows' ? '.venv/Scripts/python.exe' : '.venv/bin/python';
        $io->note('Developer documentation built in dev-doc/site/. Preview locally from dev-doc: '.$python.' -m mkdocs serve --dev-addr 127.0.0.1:8001. SvelteKit builds deferred until Setup completes.');
        return Command::SUCCESS;
    }
}
