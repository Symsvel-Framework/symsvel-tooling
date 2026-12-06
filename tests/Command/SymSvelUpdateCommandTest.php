<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Command;

use PHPUnit\Framework\TestCase;
use SymSvel\Tooling\Command\SymSvelUpdateCommand;
use SymSvel\Tooling\SymSvelToolingBundle;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Translation\Loader\PhpFileLoader;
use Symfony\Component\Translation\Translator;

final class SymSvelUpdateCommandTest extends TestCase
{
    public function testCommandUsesTheNativeGlobalUpdaterAndLocalizedMessages(): void
    {
        $root = dirname(__DIR__, 2);
        $translator = new Translator('en');
        $translator->addLoader('php', new PhpFileLoader());
        $translator->setFallbackLocales(['en']);
        foreach (['fr', 'en'] as $locale) {
            $translator->addResource('php', $root.'/translations/tooling_update.'.$locale.'.php', $locale, 'tooling_update');
        }
        $fr = require $root.'/translations/tooling_update.fr.php';
        $en = require $root.'/translations/tooling_update.en.php';
        self::assertSame(array_keys($en), array_keys($fr));
        foreach ($en as $key => $message) {
            self::assertNotSame('', $message);
            self::assertNotSame('', $fr[$key]);
            self::assertNotSame($key, $translator->trans($key, [], 'tooling_update', 'fr'));
            self::assertSame($message, $translator->trans($key, [], 'tooling_update', 'es'));
        }
        foreach (['fr_FR' => 'fr', 'en' => 'en', 'de' => 'en'] as $requested => $expected) {
            $command = new SymSvelUpdateCommand('/unavailable/backend', 'prod', $translator, $requested);
            $tester = new CommandTester($command);
            self::assertSame('symsvel:update', $command->getName());
            self::assertSame($translator->trans('update.description', [], 'tooling_update', $expected), $command->getDescription());
            self::assertSame(1, $tester->execute([]));
            self::assertStringContainsString($translator->trans('update.environment_refused', [], 'tooling_update', $expected), preg_replace('/\s+/', ' ', $tester->getDisplay()));
        }
        $source = file_get_contents((new \ReflectionClass(SymSvelUpdateCommand::class))->getFileName());
        self::assertStringContainsString('->updateWorkspace(', $source);
        $bundle = file_get_contents((new \ReflectionClass(SymSvelToolingBundle::class))->getFileName());
        self::assertStringContainsString('->set(SymSvelUpdateCommand::class)', $bundle);
        self::assertStringNotContainsString('->set(WorkspaceUpdater::class)', $bundle);
    }
}
