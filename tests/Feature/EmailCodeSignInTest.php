<?php

namespace Tests\Feature;

use App\Mail\GenericMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class EmailCodeSignInTest extends TestCase
{
    use RefreshDatabase;

    private function requestCode(string $email): string
    {
        Mail::fake();

        $this->postJson('/api/v1/login/email', ['email' => $email])->assertStatus(202);

        $code = null;
        Mail::assertQueued(GenericMail::class, function (GenericMail $mail) use ($email, &$code) {
            if (! $mail->hasTo($email) || ! preg_match('/\b(\d{6})\b/', $mail->body, $match)) {
                return false;
            }
            $code = $match[1];

            return true;
        });

        return $code;
    }

    public function test_existing_user_signs_in_with_emailed_code(): void
    {
        $user = User::factory()->create(['email' => 'amara@example.com']);

        $code = $this->requestCode('amara@example.com');

        $this->postJson('/api/v1/login/email/verify', ['email' => 'amara@example.com', 'code' => $code])
            ->assertOk()
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonStructure(['data' => ['token']]);
    }

    public function test_new_email_gets_an_account_with_default_wallet_and_groups(): void
    {
        $code = $this->requestCode('new.person@example.com');

        $this->postJson('/api/v1/login/email/verify', ['email' => 'new.person@example.com', 'code' => $code])
            ->assertOk()
            ->assertJsonStructure(['data' => ['token', 'user']]);

        $user = User::where('email', 'new.person@example.com')->firstOrFail();
        $this->assertNotNull($user->email_verified_at);
        $this->assertSame(1, $user->wallets()->count());
        $this->assertGreaterThan(0, $user->groups()->count());
    }

    public function test_wrong_code_is_rejected(): void
    {
        User::factory()->create(['email' => 'amara@example.com']);
        $code = $this->requestCode('amara@example.com');
        $wrong = $code === '000000' ? '111111' : '000000';

        $this->postJson('/api/v1/login/email/verify', ['email' => 'amara@example.com', 'code' => $wrong])
            ->assertStatus(422);
    }

    public function test_a_code_works_only_once(): void
    {
        User::factory()->create(['email' => 'amara@example.com']);
        $code = $this->requestCode('amara@example.com');
        $payload = ['email' => 'amara@example.com', 'code' => $code];

        $this->postJson('/api/v1/login/email/verify', $payload)->assertOk();
        $this->postJson('/api/v1/login/email/verify', $payload)->assertStatus(422);
    }
}
