<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Locale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

class TranslationsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, string> message => file it first appears in
     */
    private function messages(): array
    {
        $finder = Finder::create()->files()->name('*.php')->in([app_path(), resource_path('views'), base_path('routes')]);
        $messages = [];
        foreach ($finder as $file) {
            preg_match_all('/(?:__|trans|trans_choice|@lang)\(\s*([\'"])((?:\\\\.|(?!\1).)+?)\1/', $file->getContents(), $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $message = $match[1] === "'" ? str_replace("\\'", "'", $match[2]) : str_replace('\\"', '"', $match[2]);
                $messages[$message] ??= $file->getRelativePathname();
            }
        }

        return $messages;
    }

    private function placeholders(string $text): array
    {
        preg_match_all('/:([A-Za-z_]+)/', $text, $matches);
        $names = array_unique(array_map('strtolower', $matches[1]));
        sort($names);

        return $names;
    }

    public function test_every_message_the_server_writes_is_translated(): void
    {
        $messages = $this->messages();
        $this->assertNotEmpty($messages);
        $problems = [];

        foreach (array_diff(Locale::SUPPORTED, ['en']) as $locale) {
            $translations = json_decode((string) file_get_contents(lang_path("{$locale}.json")), true);
            foreach ($messages as $message => $file) {
                $translation = $translations[$message] ?? null;
                if (! is_string($translation) || $translation === '') {
                    $problems[] = "{$locale}: missing \"{$message}\" ({$file})";
                } elseif ($this->placeholders($translation) !== $this->placeholders($message)) {
                    $problems[] = "{$locale}: placeholders differ in \"{$message}\"";
                }
            }
        }

        $this->assertSame([], $problems);
    }

    public function test_validation_errors_follow_the_request_language(): void
    {
        $this->actingAs(User::factory()->create())
            ->postJson('/api/v1/wallets', [], ['Accept-Language' => 'fr-FR,fr;q=0.9,en;q=0.8'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'Le champ nom est obligatoire.');
    }

    public function test_validation_errors_come_back_in_arabic(): void
    {
        $this->actingAs(User::factory()->create())
            ->postJson('/api/v1/wallets', [], ['Accept-Language' => 'ar-EG,ar;q=0.9'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'حقل الاسم مطلوب.');
    }

    public function test_validation_errors_come_back_in_russian(): void
    {
        $this->actingAs(User::factory()->create())
            ->postJson('/api/v1/wallets', [], ['Accept-Language' => 'ru-RU,ru;q=0.9'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'Поле имя обязательно.');
    }

    public function test_an_unsupported_language_falls_back_to_english(): void
    {
        $this->actingAs(User::factory()->create())
            ->postJson('/api/v1/wallets', [], ['Accept-Language' => 'ja'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'The name field is required.');
    }
}
