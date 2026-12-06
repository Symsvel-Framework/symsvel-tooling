<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Installation;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use SymSvel\Tooling\Installation\DevDocumentationPublisher;
use SymSvel\Tooling\Installation\WorkspaceInitializer;
use SymSvel\Tooling\Module\ModuleMaker;

final class DevDocumentationPublisherTest extends TestCase
{
    private string $workspace;

    protected function setUp(): void
    {
        $this->workspace = sys_get_temp_dir().'/symsvel-doc-publisher-'.bin2hex(random_bytes(8));
        mkdir($this->workspace.'/backend/docs/guides/01-getting-started', 0775, true);
        mkdir($this->workspace.'/backend/vendor/composer', 0775, true);
        mkdir($this->workspace.'/backend/vendor/symsvel-framework/core/docs/guides/06-reference', 0775, true);
        mkdir($this->workspace.'/backend/vendor/symsvel-framework/tooling/docs/guides/02-development', 0775, true);
        mkdir($this->workspace.'/bo/docs/guides/06-reference', 0775, true);
        (new WorkspaceInitializer())->initialize($this->workspace);
        file_put_contents($this->workspace.'/backend/docs/ci.md', '# Historique CI réservé aux mainteneurs');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+XlZsAAAAASUVORK5CYII=', true);
        mkdir($this->workspace.'/backend/docs/guides/01-getting-started/images');
        file_put_contents($this->workspace.'/backend/docs/guides/01-getting-started/images/setup.png', $png);
        mkdir($this->workspace.'/backend/docs/images');
        file_put_contents($this->workspace.'/backend/docs/images/maintainer.png', $png);
        mkdir($this->workspace.'/admin-doc/docs/images');
        file_put_contents($this->workspace.'/admin-doc/docs/images/private.png', $png);
        file_put_contents($this->workspace.'/backend/docs/guides/01-getting-started/setup.md', "# Installer le Back\n\nLe vrai guide.\n");
        file_put_contents($this->workspace.'/backend/vendor/symsvel-framework/core/docs/guides/06-reference/core.md', '# Contrat Core');
        file_put_contents($this->workspace.'/backend/vendor/symsvel-framework/tooling/docs/guides/02-development/tooling.md', '# Tooling');
        file_put_contents($this->workspace.'/bo/docs/guides/06-reference/bo.md', '# Composants BO');
        file_put_contents($this->workspace.'/admin-doc/docs/secret.md', '# Privé administration');
        file_put_contents($this->workspace.'/user-doc/docs/secret.md', '# Privé utilisateur');

        $module = (new ModuleMaker())->create($this->workspace, 'catalogue', 'symsvel-framework', 'bo');
        file_put_contents($module.'/docs/admin/secret.md', '# Module administration privé');
        mkdir($module.'/docs/dev/guides');
        file_put_contents($module.'/docs/dev/guides/index.md', '# Catalogue : guide');
        file_put_contents($module.'/docs/dev/ci.md', '# Historique du module');
        symlink($module, $this->workspace.'/backend/vendor/symsvel-framework/module-catalogue');
        file_put_contents(
            $this->workspace.'/backend/vendor/composer/installed.json',
            json_encode(['packages' => [
                ['name' => 'symsvel-framework/module-catalogue',
                 'install-path' => '../symsvel-framework/module-catalogue'],
            ]], JSON_THROW_ON_ERROR),
        );
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', '--', $this->workspace]))->mustRun();
    }

    public function testDeveloperSiteContainsRealSourcesAndNeverAdminUserPages(): void
    {
        $publisher = new DevDocumentationPublisher();
        $result = $publisher->synchronize($this->workspace);
        self::assertGreaterThanOrEqual(5, $result['pages']);

        $generated = $this->workspace.'/dev-doc/docs/symsvel';
        self::assertStringContainsString('Le vrai guide.', (string) file_get_contents($generated.'/01-getting-started/setup.md'));
        self::assertFileExists($generated.'/06-reference/core.md');
        self::assertFileDoesNotExist($generated.'/ci.md');
        self::assertStringNotContainsString('Historique CI', (string) file_get_contents($generated.'/index.md'));
        self::assertFileExists($generated.'/01-getting-started/index.md');
        self::assertFileEquals($this->workspace.'/backend/docs/guides/01-getting-started/images/setup.png', $generated.'/01-getting-started/images/setup.png');
        self::assertFileDoesNotExist($generated.'/images/maintainer.png');
        self::assertFileDoesNotExist($generated.'/images/private.png');
        self::assertStringContainsString('Prise en main', (string) file_get_contents($generated.'/index.md'));
        self::assertFileExists($generated.'/02-development/tooling.md');
        self::assertFileExists($generated.'/06-reference/bo.md');
        self::assertFileExists($generated.'/03-modules/catalogue/index.md');
        self::assertStringContainsString('Installer le Back', (string) file_get_contents($generated.'/index.md'));
        self::assertStringNotContainsString('](symsvel/index.md)', (string) file_get_contents($this->workspace.'/dev-doc/docs/index.md'));
        self::assertStringNotContainsString('À compléter.', (string) file_get_contents($this->workspace.'/dev-doc/docs/index.md'));
        self::assertStringContainsString('## Prise en main', (string) file_get_contents($this->workspace.'/dev-doc/docs/index.md'));
        self::assertStringContainsString('symsvel/01-getting-started/setup.md', (string) file_get_contents($this->workspace.'/dev-doc/docs/index.md'));
        $configuration = (string) file_get_contents($this->workspace.'/dev-doc/mkdocs.yml');
        self::assertStringContainsString('name: material', $configuration);
        self::assertStringContainsString('scheme: default', $configuration);
        self::assertStringContainsString('scheme: slate', $configuration);
        self::assertStringContainsString('content.code.copy', $configuration);
        self::assertStringContainsString('symsvel/assets/theme/symsvel.css', $configuration);
        self::assertStringContainsString('symsvel-welcome', (string) file_get_contents($this->workspace.'/dev-doc/docs/index.md'));
        foreach (['mark.png', 'zeko.webp', 'symsvel.css'] as $file) {
            self::assertFileEquals(dirname(__DIR__, 2).'/resources/documentation/theme/'.$file, $generated.'/assets/theme/'.$file);
        }
        self::assertStringContainsString('title: Sommaire', $configuration);
        self::assertStringContainsString('nav:', $configuration);
        self::assertStringNotContainsString('Guides SymSvel: symsvel/index.md', $configuration);
        self::assertFileExists($generated.'/index.md');
        self::assertStringContainsString('"Prise en main":', $configuration);
        self::assertStringContainsString('"Installer le Back": "symsvel/01-getting-started/setup.md"', $configuration);
        self::assertStringContainsString('"Catalogue : guide": "symsvel/03-modules/catalogue/index.md"', $configuration);
        self::assertStringContainsString('/docs/symsvel/', (string) file_get_contents($this->workspace.'/dev-doc/.gitignore'));
        self::assertFileDoesNotExist($generated.'/03-modules/catalogue/secret.md');
        self::assertFileDoesNotExist($generated.'/03-modules/catalogue/ci.md');
        self::assertStringContainsString('Catalogue : guide', (string) file_get_contents($generated.'/03-modules/catalogue/index.md'));
        self::assertStringNotContainsString('Privé administration', (string) file_get_contents($generated.'/index.md'));
        self::assertStringNotContainsString('Privé utilisateur', (string) file_get_contents($generated.'/index.md'));

        file_put_contents($this->workspace.'/backend/docs/guides/01-getting-started/setup.md', '# Mise à jour du guide');
        $publisher->synchronize($this->workspace);
        self::assertStringContainsString('Mise à jour du guide', (string) file_get_contents($generated.'/01-getting-started/setup.md'));
        self::assertStringContainsString('Mise à jour du guide', (string) file_get_contents($this->workspace.'/dev-doc/docs/index.md'));
        file_put_contents($this->workspace.'/dev-doc/docs/index.md', "\nMa note personnelle.\n", FILE_APPEND);
        $customized = file_get_contents($this->workspace.'/dev-doc/docs/index.md');
        $publisher->synchronize($this->workspace);
        self::assertSame($customized, file_get_contents($this->workspace.'/dev-doc/docs/index.md'));
    }

    public function testUpgradesUnmodifiedLegacyLandingPage(): void
    {
        $home = $this->workspace.'/dev-doc/docs/index.md';
        file_put_contents($home, "# Documentation développeur SymSvel\n\n".
            "Documentation locale de développement, issue des sources du framework et des modules installés.\n\n".
            "**[Parcourir les guides et références SymSvel](symsvel/index.md)**\n");
        (new DevDocumentationPublisher())->synchronize($this->workspace);
        self::assertStringContainsString('## Prise en main', (string) file_get_contents($home));
    }

    public function testRemovingModulePrunesItsDeveloperPagesButKeepsFrameworkDocs(): void
    {
        $publisher = new DevDocumentationPublisher();
        $publisher->synchronize($this->workspace);
        $generated = $this->workspace.'/dev-doc/docs/symsvel';
        self::assertFileExists($generated.'/03-modules/catalogue/index.md');

        unlink($this->workspace.'/backend/vendor/symsvel-framework/module-catalogue');
        file_put_contents(
            $this->workspace.'/backend/vendor/composer/installed.json',
            '{"packages":[]}',
        );
        $publisher->synchronize($this->workspace);

        self::assertDirectoryDoesNotExist($generated.'/03-modules/catalogue');
        self::assertFileExists($generated.'/01-getting-started/setup.md');
        self::assertStringNotContainsString('03-modules/catalogue/index.md', (string) file_get_contents($generated.'/index.md'));
        self::assertStringNotContainsString('03-modules/catalogue/index.md', (string) file_get_contents($this->workspace.'/dev-doc/mkdocs.yml'));
    }

    public function testMigratesLegacyLayoutAndMaintainsProjectPagesWithoutOverwritingCustomConfiguration(): void
    {
        $root = $this->workspace.'/dev-doc';
        $legacy = "site_name: SymSvel - Documentation développeur\nsite_url: ''\ndocs_dir: docs\nsite_dir: site\nuse_directory_urls: false\nplugins: []\n";
        file_put_contents($root.'/mkdocs.yml', $legacy."nav:\n  - Accueil: index.md\n");
        file_put_contents($root.'/requirements.txt', "mkdocs>=1.6,<2\n");
        mkdir($root.'/docs/project');
        file_put_contents($root.'/docs/project/notes.md', '# Mes notes');
        $publisher = new DevDocumentationPublisher();
        $publisher->synchronize($this->workspace);
        $config = file_get_contents($root.'/mkdocs.yml');
        self::assertStringContainsString('name: material', $config);
        self::assertStringContainsString('Documentation du projet:', $config);
        self::assertStringContainsString('"project/notes.md"', $config);
        self::assertStringContainsString('mkdocs-material', (string) file_get_contents($root.'/requirements.txt'));
        $publisher->synchronize($this->workspace);
        self::assertSame($config, file_get_contents($root.'/mkdocs.yml'));
        unlink($root.'/docs/project/notes.md');
        $publisher->synchronize($this->workspace);
        self::assertStringNotContainsString('project/notes.md', (string) file_get_contents($root.'/mkdocs.yml'));
        file_put_contents($root.'/mkdocs.yml', "\n# Custom config\n", FILE_APPEND);
        $custom = file_get_contents($root.'/mkdocs.yml');
        $publisher->synchronize($this->workspace);
        self::assertSame($custom, file_get_contents($root.'/mkdocs.yml'));
    }

    public function testMigratesPreviousUnmarkedMaterialConfiguration(): void
    {
        $root = $this->workspace.'/dev-doc';
        $previous = <<<'YAML'
site_name: SymSvel - Documentation développeur
site_url: ''
docs_dir: docs
site_dir: site
use_directory_urls: false
theme:
  name: material
  language: fr
  font: false
  features:
    - toc.follow
    - navigation.top
plugins:
  - search
  - offline
markdown_extensions:
  - toc:
      title: Sommaire
      permalink: true
YAML;
        file_put_contents($root.'/mkdocs.yml', $previous."\n");
        file_put_contents($root.'/requirements.txt', "mkdocs>=1.6,<2\nmkdocs-material>=9.6,<10\n");
        $publisher = new DevDocumentationPublisher();
        $publisher->synchronize($this->workspace);
        $config = file_get_contents($root.'/mkdocs.yml');
        self::assertStringContainsString('symsvel/assets/theme/symsvel.css', $config);
        $publisher->synchronize($this->workspace);
        self::assertSame($config, file_get_contents($root.'/mkdocs.yml'));
    }

    public function testPreservesCustomPythonRequirementsAndTheirConfiguration(): void
    {
        $root = $this->workspace.'/dev-doc';
        $config = file_get_contents($root.'/mkdocs.yml');
        $requirements = "mkdocs>=1.6,<2\n# My own requirements\n";
        file_put_contents($root.'/requirements.txt', $requirements);
        (new DevDocumentationPublisher())->synchronize($this->workspace);
        self::assertSame($config, file_get_contents($root.'/mkdocs.yml'));
        self::assertSame($requirements, file_get_contents($root.'/requirements.txt'));
    }

    public function testNeverOverwritesCustomLandingPageOrReservedGeneratedDirectory(): void
    {
        $publisher = new DevDocumentationPublisher();
        file_put_contents($this->workspace.'/dev-doc/docs/index.md', "# Documentation personnalisée\n");
        $publisher->synchronize($this->workspace);
        self::assertSame("# Documentation personnalisée\n", file_get_contents($this->workspace.'/dev-doc/docs/index.md'));
        $generated = $this->workspace.'/dev-doc/docs/symsvel';
        file_put_contents($generated.'/.generated-by-symsvel', 'untrusted');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Custom docs/symsvel directory');
        $publisher->synchronize($this->workspace);
    }

    public function testRejectsInvalidImageBeforeReplacingGeneratedGuides(): void
    {
        $publisher = new DevDocumentationPublisher();
        $publisher->synchronize($this->workspace);
        $generated = $this->workspace.'/dev-doc/docs/symsvel';
        $before = file_get_contents($generated.'/index.md');
        file_put_contents($this->workspace.'/backend/docs/guides/01-getting-started/images/bad.png', '<script>not an image</script>');
        try {
            $publisher->synchronize($this->workspace);
            self::fail('Invalid image must not be published.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Invalid documentation image: 01-getting-started/images/bad.png', $e->getMessage());
            self::assertSame($before, file_get_contents($generated.'/index.md'));
        }
    }

    public function testRefusesSymbolicGeneratedDirectory(): void
    {
        symlink($this->workspace.'/admin-doc', $this->workspace.'/dev-doc/docs/symsvel');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('symlinked MkDocs destination');
        (new DevDocumentationPublisher())->synchronize($this->workspace);
    }
}
