<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Installation;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use SymSvel\Tooling\Installation\ProductionHttpAccountSelection;
use SymSvel\Tooling\Installation\ProductionRuntimePermissions;

final class ProductionHttpAccountSelectionTest extends TestCase
{
    private function deployment(): array
    {
        if (PHP_OS_FAMILY !== 'Linux' || !function_exists('posix_geteuid') || posix_geteuid() === 0) {
            self::markTestSkipped('Non-root Linux account required.');
        }

        return posix_getpwuid(posix_geteuid());
    }

    public function testExplicitSelectionAndManualEntryNeverGuessAccount(): void
    {
        $deployment = $this->deployment();
        $selection = new ProductionHttpAccountSelection();
        $worker = posix_getpwnam('nobody');
        if ($worker === false || $worker['uid'] === $deployment['uid']) {
            self::markTestSkipped('Distinct unprivileged fixture account required.');
        }
        $processes = "0 php-fpm: pool bad\n".$worker['uid']." php-fpm: pool project\n"
            .$worker['uid']." php-fpm: pool duplicate\n";
        $lines = [];
        $write = static function (string $line) use (&$lines): void { $lines[] = $line; };
        self::assertSame($worker['name'], $selection->choose($deployment, $processes, static fn () => '2', $write));
        self::assertCount(4, $lines); // introduction, deployment, one worker, manual
        self::assertStringContainsString($worker['name'], $lines[2]);
        $answers = ['m', $deployment['name']];
        self::assertSame($deployment['name'], $selection->choose($deployment, '', static function () use (&$answers) {
            return array_shift($answers);
        }, $write));
    }

    public function testBlankOrCancelledSelectionStopsAndRootIsRejected(): void
    {
        $deployment = $this->deployment();
        $selection = new ProductionHttpAccountSelection();
        $write = static function (): void {};
        foreach ([null, '', '0', '999', 'root'] as $answer) {
            try {
                $selection->choose($deployment, '', static fn () => $answer, $write);
                self::fail('An explicit valid selection is required.');
            } catch (\RuntimeException $error) {
                self::assertSame('runtime_permissions.selection_cancelled', $error->getMessage());
            }
        }
        $answers = ['m', 'root'];
        $this->expectExceptionMessage('runtime_permissions.invalid_account');
        $selection->choose($deployment, '', static function () use (&$answers) {
            return array_shift($answers);
        }, $write);
    }

    public function testFirstInstallPreparesRootsAndDoesNotPromptAgain(): void
    {
        $this->deployment();
        $workspace = sys_get_temp_dir().'/symsvel-http-choice-'.bin2hex(random_bytes(8));
        $backend = $workspace.'/backend';
        $fs = new Filesystem();
        $fs->mkdir($backend);
        $previous = getenv('SYMSVEL_PRODUCTION_HTTP_USER', true);
        putenv('SYMSVEL_PRODUCTION_HTTP_USER');
        try {
            $selection = new ProductionHttpAccountSelection();
            $write = static function (): void {};
            $selection->prepareInitial($backend, static fn () => '1', $write);
            self::assertDirectoryExists($backend.'/var/cache');
            self::assertDirectoryExists($backend.'/var/log');
            $fs->dumpFile($backend.'/var/log/retained.log', 'keep');
            $neverAsk = static function (): never { self::fail('Unexpected interactive question.'); };
            $selection->prepareInitial($backend, $neverAsk, $write);
            self::assertSame('keep', file_get_contents($backend.'/var/log/retained.log'));

            // Completed or even malformed state must never enable a new grant.
            $fs->remove($backend.'/var');
            $fs->dumpFile($workspace.'/.symsvel/setup.json', '');
            $selection->prepareInitial($backend, $neverAsk, $write);
            self::assertDirectoryDoesNotExist($backend.'/var');
            $fs->remove($workspace.'/.symsvel');

            // An explicit override remains the existing precache's responsibility.
            putenv('SYMSVEL_PRODUCTION_HTTP_USER='.$this->deployment()['name']);
            $selection->prepareInitial($backend, $neverAsk, $write);
            self::assertDirectoryDoesNotExist($backend.'/var');
        } finally {
            putenv($previous === false ? 'SYMSVEL_PRODUCTION_HTTP_USER' : 'SYMSVEL_PRODUCTION_HTTP_USER='.$previous);
            $fs->remove($workspace);
        }
    }

    public function testInteractiveTranslationsHaveMatchingPlaceholders(): void
    {
        $base = dirname(__DIR__, 2).'/translations/runtime_permissions.';
        $en = require $base.'en.php';
        $fr = require $base.'fr.php';
        foreach ($en as $key => $value) {
            preg_match_all('/%[a-z_]+%/', $value, $expected);
            preg_match_all('/%[a-z_]+%/', $fr[$key], $actual);
            self::assertEqualsCanonicalizing($expected[0], $actual[0], $key);
        }
        $params = ['%number%' => '2', '%account%' => 'fixture', '%uid%' => '123'];
        foreach (['en', 'fr', 'de'] as $locale) {
            $message = ProductionRuntimePermissions::text('runtime_permissions.choice_fpm', $locale, $params);
            self::assertStringContainsString('fixture', $message);
            self::assertStringContainsString('123', $message);
            self::assertStringNotContainsString('%', $message);
        }
    }
}
