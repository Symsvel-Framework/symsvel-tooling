<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Installation;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class GitProductionDeliveryTest extends TestCase
{
    private string $root;
    private string $backend;
    private string $marker;
    private string $revision;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/symsvel-git-delivery-'.bin2hex(random_bytes(8));
        $this->backend = $this->root.'/backend';
        $this->marker = $this->root.'/.symsvel/maintenance.json';
        mkdir($this->backend.'/src/Maintenance', 0777, true);
        mkdir($this->backend.'/bin', 0777, true);
        mkdir($this->root.'/.symsvel', 0777, true);
        file_put_contents($this->root.'/.symsvel/setup.json', '{"schema":1,"status":"completed"}');
        touch($this->root.'/.symsvel/maintenance-requests.lock');
        file_put_contents($this->backend.'/src/Maintenance/TechnicalMaintenance.php', '<?php');
        // Stand-in for the freshly installed Symfony readiness command. Exercise
        // its exact arguments, active marker and the real cross-process lock.
        file_put_contents($this->backend.'/bin/console', <<<'PHP'
<?php
$root = dirname(__DIR__, 2);
$marker = json_decode(file_get_contents($root.'/.symsvel/maintenance.json'), true);
$expected = ['symsvel:production:verify', '--env=prod', '--no-interaction', '--revision='.$marker['revision']];
if (array_slice($argv, 1) !== $expected) exit(4);
$lock = fopen($root.'/.symsvel/maintenance-requests.lock', 'rb');
if (flock($lock, LOCK_SH | LOCK_NB)) exit(5);
file_put_contents($root.'/calls', "verify\n", FILE_APPEND);
exit(is_file($root.'/fail-verify') ? 1 : 0);
PHP);
        $this->git(['init', '-q', '-b', 'main']);
        $this->git(['add', '.']);
        $this->git(['-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.test', 'commit', '-qm', 'fixture']);
        $this->revision = trim($this->git(['rev-parse', 'HEAD']));
    }

    protected function tearDown(): void
    {
        (new \Symfony\Component\Filesystem\Filesystem())->remove($this->root);
    }

    /** @param list<string> $args */
    private function git(array $args): string
    {
        $process = new Process(['git', ...$args], $this->backend);
        $process->mustRun();
        return $process->getOutput();
    }

    private function deliver(?string $revision = null): Process
    {
        $adapter = dirname(__DIR__, 2).'/bin/symsvel-production-deliver.php';
        $mutation = <<<'PHP'
$root = dirname(getcwd());
if (!is_file($root.'/.symsvel/maintenance.json')) exit(2);
$lock = fopen($root.'/.symsvel/maintenance-requests.lock', 'rb');
if (flock($lock, LOCK_SH | LOCK_NB)) exit(3);
file_put_contents($root.'/calls', "mutate\n", FILE_APPEND);
exit(is_file($root.'/fail-mutation') ? 1 : 0);
PHP;
        $process = new Process([PHP_BINARY, $adapter, $this->backend, $revision ?? $this->revision, '', '--', PHP_BINARY, '-r', $mutation]);
        $process->run();
        return $process;
    }

    public function testSuccessOnlyReleasesAfterFreshVerification(): void
    {
        $result = $this->deliver();
        self::assertTrue($result->isSuccessful(), $result->getErrorOutput());
        self::assertSame("mutate\nverify\n", file_get_contents($this->root.'/calls'));
        self::assertFileDoesNotExist($this->marker);
    }

    public function testFailuresKeepExactMarkerAndRetryUsesSameRevision(): void
    {
        touch($this->root.'/fail-mutation');
        self::assertFalse($this->deliver()->isSuccessful());
        self::assertSame("mutate\n", file_get_contents($this->root.'/calls'));
        self::assertSame($this->revision, json_decode(file_get_contents($this->marker), true)['revision']);
        self::assertFalse($this->deliver(str_repeat('b', 40))->isSuccessful());
        self::assertSame("mutate\n", file_get_contents($this->root.'/calls'));
        unlink($this->root.'/fail-mutation');
        touch($this->root.'/fail-verify');
        self::assertFalse($this->deliver()->isSuccessful());
        self::assertFileExists($this->marker);
        self::assertSame("mutate\nmutate\nverify\n", file_get_contents($this->root.'/calls'));
        unlink($this->root.'/fail-verify');
        self::assertTrue($this->deliver()->isSuccessful());
        self::assertFileDoesNotExist($this->marker);
    }

    public function testOldGateCannotStartNativeDelivery(): void
    {
        unlink($this->root.'/.symsvel/maintenance-requests.lock');
        self::assertFalse($this->deliver()->isSuccessful());
        self::assertFileDoesNotExist($this->marker);
        self::assertFileDoesNotExist($this->root.'/calls');
    }

    public function testWrongDeliveredRevisionCannotReleaseMaintenance(): void
    {
        self::assertFalse($this->deliver(str_repeat('b', 40))->isSuccessful());
        self::assertSame("mutate\n", file_get_contents($this->root.'/calls'));
        self::assertFileExists($this->marker);
    }
}
