<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Command;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use SymSvel\Tooling\Command\SymSvelProductionVerifyCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class SymSvelProductionVerifyCommandTest extends TestCase
{
    private string $root;
    private const REVISION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/symsvel-verify-'.bin2hex(random_bytes(8));
        mkdir($this->root.'/backend', 0700, true);
        mkdir($this->root.'/.symsvel', 0700);
        file_put_contents($this->root.'/.symsvel/setup.json', '{"schema":1,"status":"completed"}');
        file_put_contents($this->root.'/.symsvel/maintenance.json', json_encode(['schema' => 1, 'revision' => self::REVISION], JSON_THROW_ON_ERROR));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root.'/.symsvel/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->root.'/.symsvel');
        rmdir($this->root.'/backend');
        rmdir($this->root);
    }

    private function response(bool $functional): JsonResponse
    {
        $response = new JsonResponse(['maintenance' => $functional, 'data' => ['status' => 'ok']], 200);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('X-SymSvel-Maintenance', $functional ? 'true' : 'false');
        if ($functional) {
            $response->headers->set('X-SymSvel-Maintenance-Mode', 'functional');
        }
        return $response;
    }

    private function runProbe(HttpKernelInterface $kernel, string $environment = 'prod', string $revision = self::REVISION): CommandTester
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        try {
            $tester = new CommandTester(new SymSvelProductionVerifyCommand($this->root.'/backend', $environment, $kernel, $connection));
            $tester->execute(['--revision' => $revision]);
            return $tester;
        } finally {
            $connection->close();
        }
    }

    public function testBothFunctionalStatesAreValidAndTechnicalMarkerIsUntouched(): void
    {
        $marker = $this->root.'/.symsvel/maintenance.json';
        $original = file_get_contents($marker);
        foreach ([false, true] as $functional) {
            $kernel = $this->createMock(HttpKernelInterface::class);
            $kernel->expects(self::once())->method('handle')->with(
                self::callback(static fn (Request $request): bool => $request->getPathInfo() === '/api/health' && $request->isMethod('GET')),
                HttpKernelInterface::MAIN_REQUEST,
                false,
            )->willReturn($this->response($functional));
            $result = $this->runProbe($kernel);
            self::assertSame(Command::SUCCESS, $result->getStatusCode());
            self::assertSame($original, file_get_contents($marker));
        }
    }

    public function testRefusesWrongRevisionAndNonProduction(): void
    {
        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->expects(self::never())->method('handle');
        self::assertSame(Command::FAILURE, $this->runProbe($kernel, 'dev')->getStatusCode());
        self::assertSame(Command::FAILURE, $this->runProbe($kernel, 'prod', str_repeat('b', 40))->getStatusCode());
        self::assertFileExists($this->root.'/.symsvel/maintenance.json');
    }

    public function testUnconfirmedOrInconsistentHealthDoesNotPass(): void
    {
        $legacy = new JsonResponse(['data' => ['status' => 'ok']]);
        $legacy->headers->set('Cache-Control', 'no-store');
        $broken = $this->response(true);
        $broken->headers->set('X-SymSvel-Maintenance', 'false');
        $technical = new JsonResponse(['maintenance' => true, 'error' => ['code' => 'maintenance']], 503);
        foreach ([$legacy, $broken, $technical] as $response) {
            $kernel = $this->createStub(HttpKernelInterface::class);
            $kernel->method('handle')->willReturn($response);
            self::assertSame(Command::FAILURE, $this->runProbe($kernel)->getStatusCode());
            self::assertFileExists($this->root.'/.symsvel/maintenance.json');
        }
    }

    public function testKernelFailureDoesNotLeakPrivateDiagnostics(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $kernel->method('handle')->willThrowException(new \RuntimeException('secret-connection-string'));
        $result = $this->runProbe($kernel);
        self::assertSame(Command::FAILURE, $result->getStatusCode());
        self::assertStringNotContainsString('secret-connection-string', $result->getDisplay());
        self::assertFileExists($this->root.'/.symsvel/maintenance.json');
    }
}
