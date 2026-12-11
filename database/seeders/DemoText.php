<?php

namespace Database\Seeders;

/**
 * Demo account wording in one language. Seeders keep English names as their keys and store
 * what this returns, so a screenshot account reads naturally in the language it is shown in.
 */
class DemoText
{
    private array $words = [];

    public function __construct(public readonly string $locale = 'en')
    {
        if ($locale !== 'en') {
            $this->words = json_decode((string) file_get_contents(self::path($locale)), true, flags: JSON_THROW_ON_ERROR);
        }
    }

    public static function supports(string $locale): bool
    {
        return $locale === 'en' || is_file(self::path($locale));
    }

    public function __invoke(string $english): string
    {
        return $this->words[$english] ?? $english;
    }

    private static function path(string $locale): string
    {
        return __DIR__ . '/demo/' . basename($locale) . '.json';
    }
}
