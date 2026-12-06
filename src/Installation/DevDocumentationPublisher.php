<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Installation;

use SymSvel\Tooling\Documentation\ComposerDocumentationAssembler;

/**
 * Copies validated developer Markdown into a reserved, generated MkDocs subtree.
 * Neither admin nor user documentation is exported to a static site.
 */
final class DevDocumentationPublisher
{
    private const GENERATED_MARKER = '.generated-by-symsvel';
    private const SECTIONS = [
        '01-getting-started' => 'Prise en main',
        '02-development' => 'Développer son application',
        '03-modules' => 'Modules',
        '04-updating' => 'Mettre à jour son application',
        '05-deployment' => 'Déployer son application',
        '06-reference' => 'Références',
    ];
    private const INITIAL_PLACEHOLDER = "# Documentation développeur SymSvel\n\nÀ compléter.\n";

    public function __construct(
        private readonly ComposerDocumentationAssembler $assembler = new ComposerDocumentationAssembler(),
    ) {
    }

    /** @return array{pages: int, path: string} */
    public function synchronize(string $workspace): array
    {
        $workspace = realpath($workspace) ?: throw new \RuntimeException('Documentation workspace not found.');
        $root = $workspace.'/dev-doc';
        $docs = $root.'/docs';
        $generated = $docs.'/symsvel';
        if (!is_dir($root) || is_link($root) || !is_dir($docs) || is_link($docs)
            || is_link($generated) || (file_exists($generated) && !is_dir($generated))) {
            throw new \RuntimeException('Invalid or symlinked MkDocs destination.');
        }

        $backend = $workspace.'/backend';
        $pages = is_dir($backend) ? $this->assembler->developerPages($backend) : [];
        if ($pages === [] && is_dir($backend.'/vendor/symsvel-framework')) {
            throw new \RuntimeException('No developer documentation sources found in the installed framework.');
        }

        $assets = is_dir($backend) ? $this->assembler->developerAssets($backend) : [];
        $stage = $docs.'/.symsvel-docs-'.bin2hex(random_bytes(6));
        if (!mkdir($stage, 0775)) {
            throw new \RuntimeException('Unable to prepare MkDocs pages.');
        }
        try {
            $index = [
                '# SymSvel Framework',
                '',
                'Installez votre environnement, développez votre application et déployez-la.',
                '',
            ];
            $sections = array_fill_keys(array_keys(self::SECTIONS), []);
            $destinations = [];
            foreach ($pages as $page) {
                if ($page['source'] === 'module') {
                    $section = '03-modules';
                    $relative = $section.'/'.$page['owner'].'/'.$page['file'];
                } else {
                    $section = explode('/', $page['file'], 2)[0];
                    if (!isset(self::SECTIONS[$section]) || !str_contains($page['file'], '/')) {
                        throw new \RuntimeException('Unknown guide section: '.$page['file']);
                    }
                    $relative = $page['file'];
                    if ($relative === $section.'/index.md') {
                        throw new \RuntimeException('Reserved section index: '.$relative);
                    }
                }
                if (isset($destinations[$relative])) {
                    throw new \RuntimeException('Developer guide collision: '.$relative);
                }
                $destinations[$relative] = true;
                $destination = $stage.'/'.$relative;
                $directory = dirname($destination);
                if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
                    throw new \RuntimeException('Unable to create '.$directory);
                }
                if (file_put_contents($destination, $page['markdown'], LOCK_EX) === false) {
                    throw new \RuntimeException('Unable to publish '.$relative);
                }
                $title = str_replace(["\r", "\n", '[', ']'], [' ', ' ', '', ''], $page['title']);
                $sections[$section][$relative] = $title;
            }
            foreach ($assets as $asset) {
                $relative = $asset['source'] === 'module'
                    ? '03-modules/'.$asset['owner'].'/'.$asset['file']
                    : $asset['file'];
                $section = explode('/', $relative, 2)[0];
                if (!isset(self::SECTIONS[$section]) || isset($destinations[$relative])) {
                    throw new \RuntimeException('Invalid or conflicting guide image: '.$relative);
                }
                $destinations[$relative] = true;
                $destination = $stage.'/'.$relative;
                $directory = dirname($destination);
                if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
                    throw new \RuntimeException('Unable to create '.$directory);
                }
                if (file_put_contents($destination, $asset['bytes'], LOCK_EX) === false) {
                    throw new \RuntimeException('Unable to publish '.$relative);
                }
            }
            $this->copyThemeAssets($stage);
            foreach (self::SECTIONS as $section => $title) {
                if ($sections[$section] === []) {
                    continue;
                }
                ksort($sections[$section], SORT_STRING);
                $index[] = '## '.$title;
                $index[] = '';
                $sectionIndex = ['# '.$title, ''];
                foreach ($sections[$section] as $relative => $pageTitle) {
                    $href = implode('/', array_map('rawurlencode', explode('/', $relative)));
                    $index[] = '- ['.$pageTitle.']('.$href.')';
                    $sectionIndex[] = '- ['.$pageTitle.']('.substr($href, strlen($section) + 1).')';
                }
                $index[] = '';
                $sectionIndex[] = '';
                if (file_put_contents($stage.'/'.$section.'/index.md', implode("\n", $sectionIndex), LOCK_EX) === false) {
                    throw new \RuntimeException('Unable to publish section index.');
                }
            }
            if ($pages === []) {
                $index[] = 'Aucun guide disponible. Installez les composants de la distribution correspondante.';
            }
            $index[] = '';
            if (file_put_contents($stage.'/index.md', implode("\n", $index), LOCK_EX) === false
                || file_put_contents($stage.'/'.self::GENERATED_MARKER, "SymSvel Tooling - generated docs\n", LOCK_EX) === false) {
                throw new \RuntimeException('Unable to create generated documentation index.');
            }

            if (is_dir($generated)) {
                $marker = $generated.'/'.self::GENERATED_MARKER;
                if (!is_file($marker) || is_link($marker)
                    || file_get_contents($marker) !== "SymSvel Tooling - generated docs\n") {
                    throw new \RuntimeException('Custom docs/symsvel directory: refusing to replace it.');
                }
                $this->removeGeneratedTree($generated);
            }
            if (!rename($stage, $generated)) {
                throw new \RuntimeException('Unable to publish developer guides.');
            }
        } finally {
            if (is_dir($stage)) {
                $this->removeGeneratedTree($stage);
            }
        }

        $home = $docs.'/index.md';
        if (!is_link($home)) {
            $previous = is_file($home) ? file_get_contents($home) : null;
            $oldLanding = "# Documentation développeur SymSvel\n\n".
                "Du premier projet au déploiement : guides pratiques et références pour les composants installés.\n\n".
                "**[Parcourir les guides et références SymSvel](symsvel/index.md)**\n";
            $legacyLanding = str_replace(
                'Du premier projet au déploiement : guides pratiques et références pour les composants installés.',
                'Documentation locale de développement, issue des sources du framework et des modules installés.',
                $oldLanding,
            );
            $owned = $previous === null || $previous === self::INITIAL_PLACEHOLDER
                || $previous === $oldLanding || $previous === $legacyLanding;
            if (is_string($previous) && preg_match('/^<!-- symsvel-home: ([a-f0-9]{64}) -->\n/', $previous, $match)) {
                $owned = hash_equals($match[1], hash('sha256', substr($previous, strlen($match[0]))));
            }
            if ($owned) {
                $landing = "# Documentation développeur SymSvel\n\n".
                    "Du premier projet au déploiement : guides pratiques et références pour les composants installés.\n\n".
                    '<aside class="symsvel-welcome" aria-label="Conseil de Zeko"><strong>Un conseil de Zeko :</strong> commencez par la prise en main, puis explorez les modules installés à votre rythme.</aside>'."\n\n";
                foreach (self::SECTIONS as $section => $title) {
                    if ($sections[$section] === []) {
                        continue;
                    }
                    $landing .= '## '.$title."\n\n";
                    foreach ($sections[$section] as $relative => $pageTitle) {
                        $href = implode('/', array_map('rawurlencode', explode('/', $relative)));
                        $landing .= '- ['.$pageTitle.'](symsvel/'.$href.")\n";
                    }
                    $landing .= "\n";
                }
                if (file_put_contents($home, '<!-- symsvel-home: '.hash('sha256', $landing)." -->\n".$landing, LOCK_EX) === false) {
                    throw new \RuntimeException('Unable to publish documentation home page.');
                }
            }
        }

        (new DevDocumentationLayout())->synchronize($root, $sections, self::SECTIONS);

        $ignore = $root.'/.gitignore';
        if (is_file($ignore) && !is_link($ignore)) {
            $existing = file_get_contents($ignore);
            if (is_string($existing) && !str_contains($existing, '/docs/symsvel/')) {
                file_put_contents($ignore, rtrim($existing)."\n/docs/symsvel/\n", LOCK_EX);
            }
        }

        return ['pages' => count($pages), 'path' => $generated];
    }

    /** The bundled theme is copied only into the reserved, staged guide tree. */
    private function copyThemeAssets(string $stage): void
    {
        $source = dirname(__DIR__, 2).'/resources/documentation/theme';
        $destination = $stage.'/assets/theme';
        if (!mkdir($destination, 0775, true)) {
            throw new \RuntimeException('Unable to prepare documentation theme assets.');
        }
        foreach (['mark.png', 'zeko.webp', 'symsvel.css'] as $file) {
            $path = $source.'/'.$file;
            if (!is_file($path) || is_link($path) || !copy($path, $destination.'/'.$file)) {
                throw new \RuntimeException('Documentation theme asset missing or invalid: '.$file);
            }
        }
    }

    private function removeGeneratedTree(string $directory): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            $path = $entry->getPathname();
            if ($entry->isLink()) {
                throw new \RuntimeException('Symlink forbidden in generated guides: '.$path);
            }
            if ($entry->isDir()) {
                if (!rmdir($path)) {
                    throw new \RuntimeException('Unable to clean up '.$path);
                }
            } elseif (!unlink($path)) {
                throw new \RuntimeException('Unable to clean up '.$path);
            }
        }
        if (!rmdir($directory)) {
            throw new \RuntimeException('Unable to clean up '.$directory);
        }
    }
}
