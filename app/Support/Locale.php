<?php

namespace App\Support;

use Illuminate\Contracts\Translation\HasLocalePreference;

class Locale
{
    public const SUPPORTED = ['en', 'fr', 'es', 'de', 'pt', 'it', 'ar', 'ru'];

    /**
     * The first supported language in an Accept-Language style value, then the owner's saved preference.
     */
    public static function resolve(?string $language, mixed $owner = null): string
    {
        foreach (self::candidates($language) as $candidate) {
            if (in_array($candidate, self::SUPPORTED, true)) {
                return $candidate;
            }
        }
        $preferred = $owner instanceof HasLocalePreference ? $owner->preferredLocale() : null;
        $preferred = is_string($preferred) ? strtolower(substr($preferred, 0, 2)) : null;

        return in_array($preferred, self::SUPPORTED, true) ? $preferred : config('app.locale', 'en');
    }

    /**
     * @return array<int, string>
     */
    private static function candidates(?string $language): array
    {
        if ($language === null || trim($language) === '') {
            return [];
        }
        $weighted = [];
        foreach (explode(',', $language) as $index => $part) {
            [$tag, $quality] = array_pad(explode(';q=', trim($part)), 2, '1');
            $weighted[] = ['tag' => strtolower(substr(trim($tag), 0, 2)), 'q' => (float) $quality, 'i' => $index];
        }
        usort($weighted, fn (array $left, array $right) => [$right['q'], $left['i']] <=> [$left['q'], $right['i']]);

        return array_column($weighted, 'tag');
    }
}
