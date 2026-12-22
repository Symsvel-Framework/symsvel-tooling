<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Command;

use SymSvel\Module\Contents\Publication\EditorialImageProjectionJournal;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Internal read-only gate; never reconcile or modify physical storage. */
#[AsCommand(name: 'symsvel:documents:projections:verify')]
final class SymSvelProjectionVerifyCommand extends Command
{
    private readonly DocumentRecoveryMessages $messages;

    public function __construct(
        private readonly EditorialImageProjectionJournal $journal,
        TranslatorInterface $translator,
        #[Autowire('%kernel.default_locale%')] private readonly string $locale='en',
    ) {
        $this->messages=new DocumentRecoveryMessages($translator);
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setDescription($this->messages->message('projection_verify_description',$this->locale))
            ->addOption('locale',null,InputOption::VALUE_REQUIRED,$this->messages->message('locale',$this->locale),$this->locale);
    }

    protected function execute(InputInterface $input,OutputInterface $output): int
    {
        $locale=$this->messages->normalizeLocale((string)$input->getOption('locale'));
        try {
            if (PHP_SAPI!=='cli') throw new \LogicException('contents.documents.active_transaction');
            $this->journal->assertMaintenanceConsistent();
            $output->writeln(OutputFormatter::escape($this->messages->message('projection_verify_success',$locale)));
            return Command::SUCCESS;
        } catch (\Throwable) {
            // Do not leak DB errors or private storage details.
            $output->writeln(OutputFormatter::escape($this->messages->message('projection_verify_failure',$locale)));
            return Command::FAILURE;
        }
    }
}
