<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\ConfigurationKeys;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\CreatesApplication;

class DemoCommandTest extends TestCase
{
    use CreatesApplication;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_newcomer_credentials_sign_in_to_an_unfinished_account(): void
    {
        $credentials = $this->createDemo('onboarding');
        $response = $this->postJson('/api/v1/login', [
            'email' => $credentials['username'],
            'password' => $credentials['password'],
        ])->assertOk();
        $user = User::findOrFail($response->json('data.user.id'));

        $this->assertFalse((bool) $user->getConfigValue(ConfigurationKeys::ONBOARDING_COMPLETE, false));
        $this->assertSame(1, $user->wallets()->count());
        $this->assertSame(0, $user->transactions()->count());
    }

    public function test_active_accounts_are_fresh_and_preserve_existing_accounts(): void
    {
        $existing = User::factory()->create();
        $before = $existing->fresh()->getAttributes();
        $first = $this->createDemo('active-month');
        $second = $this->createDemo('active-month');

        $this->assertNotSame($first['username'], $second['username']);
        $this->assertNotSame($first['password'], $second['password']);
        $this->assertSame($before, $existing->fresh()->getAttributes());

        foreach ([$first, $second] as $credentials) {
            $response = $this->postJson('/api/v1/login', [
                'email' => $credentials['username'],
                'password' => $credentials['password'],
            ])->assertOk();
            $user = User::findOrFail($response->json('data.user.id'));

            $this->assertTrue((bool) $user->getConfigValue(ConfigurationKeys::ONBOARDING_COMPLETE));
            $this->assertSame(3, $user->wallets()->count());
            $this->assertGreaterThan(30, $user->transactions()->count());
            $this->assertSame(1, $user->transfers()->count());
            $this->assertSame(5, $user->budgets()->count());
            $lastMonth = now()->startOfMonth()->subMonth();
            $this->assertGreaterThan(30, $user->transactions()
                ->whereBetween('datetime', [$lastMonth, $lastMonth->copy()->endOfMonth()])->count());
            $this->assertSame(0, $user->transactions()->where('datetime', '>', now())->count());
            $this->assertSame(['EUR', 'USD'], $user->wallets()->distinct()->orderBy('currency')->pluck('currency')->all());
            $this->assertEqualsWithDelta(
                1850 + $user->transactions()->whereHas('wallet', fn ($query) => $query->where('name', 'Main Checking'))
                    ->get()->sum(fn ($transaction) => $transaction->type === 'expense' ? -$transaction->amount : $transaction->amount),
                $user->wallets()->where('name', 'Main Checking')->value('balance'),
                0.001,
            );
        }
    }

    public function test_shared_space_owner_sees_a_seeded_shared_space(): void
    {
        $credentials = $this->createDemo('shared-space');
        $token = $this->postJson('/api/v1/login', [
            'email' => $credentials['username'],
            'password' => $credentials['password'],
        ])->assertOk()->json('data.token');
        $this->withToken($token);

        $this->getJson('/api/v1/workspaces')->assertOk()->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.slug', $credentials['workspace'])
            ->assertJsonMissingPath('data.data.0.kind')
            ->assertJsonPath('data.data.0.role', 'owner')
            ->assertJsonPath('data.data.0.member_count', 2);
        $base = '/api/v1/workspaces/' . $credentials['workspace'];
        $this->getJson($base . '/finance')->assertOk()->assertJsonCount(1, 'data.wallets')
            ->assertJsonCount(2, 'data.budgets')->assertJsonCount(4, 'data.categories')->assertJsonCount(1, 'data.groups');
        $this->getJson($base . '/transactions')->assertOk()->assertJsonPath('data.total', 11);
        $this->getJson($base . '/invitations')->assertOk()->assertJsonCount(1, 'data');
        $this->assertMatchesRegularExpression('#^/invitations/[A-Za-z0-9]+$#', $credentials['invitation']);
        $this->getJson('/api/v1/workspaces/invitations/' . basename($credentials['invitation']))->assertOk();
    }

    public function test_shared_space_stays_an_empty_draft_where_changes_are_not_allowed(): void
    {
        $entitlements = \Mockery::mock(\Whilesmart\Entitlements\Contracts\Entitlements::class)->shouldIgnoreMissing();
        $entitlements->shouldReceive('allows')->andReturnUsing(fn ($owner) => ! $owner instanceof \App\Models\Workspace);
        $this->app->instance(\Whilesmart\Entitlements\Contracts\Entitlements::class, $entitlements);

        $credentials = $this->createDemo('shared-space');
        $this->assertArrayNotHasKey('invitation', $credentials);
        $workspace = \App\Models\Workspace::where('slug', $credentials['workspace'])->firstOrFail();
        $this->assertSame(1, $workspace->members()->distinct()->count('users.id'));
        $this->assertSame(0, \App\Models\Wallet::where('owner_type', \App\Models\Workspace::class)->where('owner_id', $workspace->id)->count());
        $this->assertSame(0, $workspace->budgets()->count());
    }

    public function test_unknown_scenarios_do_not_create_accounts(): void
    {
        $before = User::count();
        $this->artisan('demo', ['scenario' => 'unknown'])->assertFailed();
        $this->assertSame($before, User::count());
    }

    public function test_screenshot_accounts_are_refused_outside_local_and_testing(): void
    {
        foreach (['production', 'staging'] as $environment) {
            $before = User::count();
            $this->app['env'] = $environment;
            try {
                $this->artisan('demo', ['scenario' => 'active-month'])->assertFailed();
                $this->assertSame($before, User::count());
            } finally {
                $this->app['env'] = 'testing';
            }
        }
    }

    public function test_active_accounts_are_written_in_the_requested_language(): void
    {
        $credentials = $this->createDemo('active-month', 'fr');
        $this->withToken($this->postJson('/api/v1/login', [
            'email' => $credentials['username'],
            'password' => $credentials['password'],
        ])->assertOk()->json('data.token'));

        $wallets = collect($this->getJson('/api/v1/wallets')->assertOk()->json('data.data'))->pluck('name')->sort()->values()->all();
        $this->assertSame(['Compte courant principal', 'Espèces', 'Épargne en dollars'], $wallets);
        $categories = collect($this->getJson('/api/v1/categories')->assertOk()->json('data.data'))->pluck('name');
        $this->assertContains('Alimentation et sorties', $categories);
        $this->assertNotContains('Food & Dining', $categories);
        $user = User::where('email', $credentials['username'])->firstOrFail();
        $this->assertSame('fr', $user->getConfigValue(ConfigurationKeys::DEFAULT_LANG));
        $this->assertSame('Julie', $user->first_name);
    }

    public function test_languages_without_demo_data_do_not_create_accounts(): void
    {
        $before = User::count();
        $this->artisan('demo', ['scenario' => 'active-month', '--locale' => 'ja'])->assertFailed();
        $this->assertSame($before, User::count());
    }

    public function test_every_demo_language_words_the_same_strings(): void
    {
        $files = glob(database_path('seeders/demo/*.json'));
        $this->assertNotEmpty($files);
        $keys = null;
        foreach ($files as $file) {
            $words = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            $this->assertNotContains('', $words, basename($file));
            $keys ??= array_keys($words);
            $this->assertEqualsCanonicalizing($keys, array_keys($words), basename($file));
        }
    }

    private function createDemo(string $scenario, string $locale = 'en'): array
    {
        $this->assertSame(0, Artisan::call('demo', ['scenario' => $scenario, '--locale' => $locale]));
        $lines = explode("\n", trim(Artisan::output()));

        return json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR);
    }
}
