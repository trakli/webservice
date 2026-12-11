<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Whilesmart\Entitlements\Contracts\Entitlements;
use Whilesmart\Entitlements\Support\AccessResult;
use Whilesmart\Entitlements\Support\AllowAllEntitlements;

class SyncPlanTest extends TestCase
{
    use RefreshDatabase;

    private const APP = ['User-Agent' => 'Dart/3.10 (dart:io)'];

    private const BROWSER = ['User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) Chrome/142.0 Safari/537.36'];

    private function onPlan(bool $paid): void
    {
        $this->app->instance(Entitlements::class, new class($paid) extends AllowAllEntitlements
        {
            public function __construct(private bool $paid) {}

            public function check(?Model $owner, string $feature): AccessResult
            {
                return $this->paid || $feature !== 'sync'
                    ? AccessResult::allow($feature)
                    : AccessResult::deny($feature, 'not_in_plan');
            }
        });
    }

    private function wallet(): array
    {
        return ['name' => 'Cash', 'type' => 'cash', 'currency' => 'USD', 'balance' => 0];
    }

    public function test_the_app_cannot_sync_on_the_free_plan(): void
    {
        $this->onPlan(paid: false);
        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/api/v1/wallets', self::APP)
            ->assertStatus(402)
            ->assertJsonPath('success', false)
            ->assertJsonPath('errors.feature', 'sync');
        $this->postJson('/api/v1/wallets', $this->wallet(), self::APP)->assertStatus(402);
        $this->assertSame(0, $user->wallets()->count());
    }

    public function test_an_app_naming_itself_is_refused_like_an_installed_one(): void
    {
        $this->onPlan(paid: false);

        $this->actingAs(User::factory()->create())
            ->getJson('/api/v1/transactions', ['X-Trakli-Client' => 'mobile'] + self::BROWSER)
            ->assertStatus(402)
            ->assertJsonPath('errors.feature', 'sync');
    }

    public function test_the_app_can_still_sign_in_and_read_the_account_on_the_free_plan(): void
    {
        $this->onPlan(paid: false);

        $this->actingAs(User::factory()->create())->getJson('/api/v1/user', self::APP)->assertOk();
        $this->getJson('/api/v1/feedback', self::APP)->assertOk();
    }

    public function test_the_web_app_keeps_working_on_the_free_plan(): void
    {
        $this->onPlan(paid: false);
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/api/v1/wallets', $this->wallet(), self::BROWSER)->assertCreated();
        $this->getJson('/api/v1/wallets', self::BROWSER)->assertOk();
    }

    public function test_the_app_syncs_on_a_paid_plan(): void
    {
        $this->onPlan(paid: true);
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/api/v1/wallets', $this->wallet(), self::APP)->assertCreated();
        $this->getJson('/api/v1/wallets', self::APP)->assertOk();
    }

    public function test_a_server_without_plans_lets_the_app_sync(): void
    {
        $this->actingAs(User::factory()->create())->getJson('/api/v1/wallets', self::APP)->assertOk();
    }
}
