<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Command;

use Doctrine\DBAL\Connection;
use SymSvel\Module\Contents\Publication\EditorialImageProjectionJournal;
use SymSvel\Tooling\Installation\TechnicalMaintenanceState;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/** Internal CLI readiness probe. No HTTP bypass, state write or release. */
#[AsCommand(name: 'symsvel:production:verify', description: 'Verify the production runtime while technical maintenance remains active')]
final class SymSvelProductionVerifyCommand extends Command
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')] private readonly string $backend,
        #[Autowire('%kernel.environment%')] private readonly string $environment,
        #[Autowire(service: 'kernel')] private readonly HttpKernelInterface $kernel,
        private readonly Connection $connection,
        private readonly TechnicalMaintenanceState $maintenance = new TechnicalMaintenanceState(),
        private readonly ?EditorialImageProjectionJournal $projectionJournal = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('revision', null, InputOption::VALUE_REQUIRED, 'Exact active delivery revision');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $revision = $input->getOption('revision');
            if (PHP_SAPI !== 'cli' || $this->environment !== 'prod' || !is_string($revision)
                || basename($this->backend) !== 'backend') {
                throw new \DomainException('Production CLI verification requires prod and an exact revision.');
            }
            $workspace = dirname($this->backend);
            $this->maintenance->assertActiveRevision($workspace, $revision);

            // Exercise the new production kernel and the actual DB connection.
            // No call to public/index.php and no network endpoint bypass.
            if ((string) $this->connection->fetchOne('SELECT 1') !== '1') {
                throw new \RuntimeException('Database readiness failed.');
            }
            $request = Request::create('/api/health', 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']);
            $response = $this->kernel->handle($request, HttpKernelInterface::MAIN_REQUEST, false);
            if ($response->getStatusCode() !== 200 || !$response->headers->hasCacheControlDirective('no-store')) {
                throw new \RuntimeException('Kernel liveness failed.');
            }
            $data = json_decode((string) $response->getContent(), true, 16, JSON_THROW_ON_ERROR);
            $state = $data['maintenance'] ?? null;
            if (($data['data']['status'] ?? null) !== 'ok' || !is_bool($state)
                || $response->headers->get('X-SymSvel-Maintenance') !== ($state ? 'true' : 'false')
                || ($state && $response->headers->get('X-SymSvel-Maintenance-Mode') !== 'functional')
                || (!$state && $response->headers->has('X-SymSvel-Maintenance-Mode'))) {
                throw new \RuntimeException('Kernel maintenance contract not confirmed.');
            }
            // Recheck the new runtime's exact authority before the native
            // supervisor releases maintenance. Refuse missing wiring too.
            if (class_exists(EditorialImageProjectionJournal::class)) {
                if ($this->projectionJournal===null || !method_exists($this->projectionJournal,'assertMaintenanceConsistent')) {
                    throw new \RuntimeException('contents.documents.module_unavailable');
                }
                $this->projectionJournal->assertMaintenanceConsistent();
            }
            $this->maintenance->assertActiveRevision($workspace, $revision);
            $output->writeln('<info>Production kernel and database verified; technical maintenance remains active.</info>');
            return Command::SUCCESS;
        } catch (\Throwable) {
            // Database and kernel exceptions may include private credentials.
            $output->writeln('<error>Production readiness verification failed; technical maintenance was not released.</error>');
            return Command::FAILURE;
        }
    }
}
