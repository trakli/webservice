<?php

namespace Tests\Unit\Support;

use App\Support\Locale;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Tests\TestCase;

class LocaleTest extends TestCase
{
    private function owner(?string $locale): HasLocalePreference
    {
        return new class ($locale) implements HasLocalePreference {
            public function __construct(private ?string $locale)
            {
            }

            public function preferredLocale(): ?string
            {
                return $this->locale;
            }
        };
    }

    public function test_the_highest_weighted_supported_language_wins(): void
    {
        $this->assertSame('de', Locale::resolve('ja;q=1.0, de;q=0.8, fr;q=0.5'));
        $this->assertSame('fr', Locale::resolve('fr-CA,en;q=0.5'));
        $this->assertSame('pt', Locale::resolve('pt-BR'));
    }

    public function test_the_owner_preference_applies_when_no_language_is_given(): void
    {
        $this->assertSame('it', Locale::resolve(null, $this->owner('it')));
        $this->assertSame('es', Locale::resolve('', $this->owner('es-ES')));
    }

    public function test_anything_unsupported_falls_back_to_the_app_locale(): void
    {
        $this->assertSame('en', Locale::resolve('ja', $this->owner('zh')));
        $this->assertSame('en', Locale::resolve(null));
    }
}
