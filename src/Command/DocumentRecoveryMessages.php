<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Command;

use Symfony\Contracts\Translation\TranslatorInterface;

/** @internal Shared native catalogue lookup for document recovery commands. */
final class DocumentRecoveryMessages
{
    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    public function normalizeLocale(string $locale): string
    {
        return str_starts_with(strtolower(str_replace('-', '_', $locale)), 'fr_') || strtolower($locale) === 'fr'
            ? 'fr' : 'en';
    }

    public function message(string $name, string $locale): string
    {
        $key = 'documents.cli.'.$name;
        $locale = $this->normalizeLocale($locale);
        $text = $this->translator->trans($key, [], 'documents_recovery_cli', $locale);

        return $text !== $key ? $text : $this->translator->trans($key, [], 'documents_recovery_cli', 'en');
    }

    public function errorMessage(\Throwable $error, string $locale): string
    {
        $key = $error->getMessage();
        if (1 === preg_match('/\Acontents\.documents\.([a-z_]+)\z/D', $key, $matches)) {
            $name = 'content_image_error_'.$matches[1];
            $text = $this->message($name, $locale);
            if ($text !== 'documents.cli.'.$name) return $text;
        }
        if (1 === preg_match('/\Ausers\.avatar\.([a-z_]+)\z/D', $key, $matches)) {
            $name = 'avatar_error_'.$matches[1];
            $text = $this->message($name, $locale);
            if ($text !== 'documents.cli.'.$name) {
                return $text;
            }
        }
        if (1 === preg_match('/\Adocuments\.(recovery|provision|lifecycle|storage|metadata)\.[a-z_]+\z/D', $key, $matches)) {
            $domain = match ($matches[1]) {
                'recovery' => 'documents_recovery',
                'provision' => 'documents_provision',
                default => 'documents',
            };
            foreach (array_unique([$locale, 'en']) as $language) {
                $translated = $this->translator->trans($key, [], $domain, $language);
                if ($translated !== $key) {
                    return $translated;
                }
            }
        }

        return $this->message('failure', $locale);
    }
}
