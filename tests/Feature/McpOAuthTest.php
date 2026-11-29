<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class McpOAuthTest extends TestCase
{
    use RefreshDatabase;

    private const CLAUDE_CALLBACK = 'https://claude.ai/api/mcp/auth_callback';

    private string $clientId;

    protected function setUp(): void
    {
        parent::setUp();

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $private);

        config([
            'client-credentials.authorization_code.private_key' => $private,
            'client-credentials.authorization_code.public_key' => openssl_pkey_get_details($key)['key'],
        ]);
    }

    public function test_an_unauthenticated_mcp_request_points_the_client_at_discovery(): void
    {
        $response = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'method' => 'tools/list', 'id' => 1])
            ->assertUnauthorized();

        $this->assertStringContainsString(
            'resource_metadata="' . url('/.well-known/oauth-protected-resource/mcp') . '"',
            $response->headers->get('WWW-Authenticate'),
        );

        $this->getJson('/.well-known/oauth-protected-resource/mcp')
            ->assertOk()
            ->assertJsonPath('resource', config('client-credentials.authorization_code.audience'))
            ->assertJsonPath('authorization_servers.0', config('client-credentials.authorization_code.issuer') ?? config('app.url'));
    }

    public function test_a_user_connects_claude_and_it_reads_their_wallets(): void
    {
        $user = User::factory()->create();
        Wallet::factory()->create(['user_id' => $user->id, 'name' => 'Mobile Money']);
        Wallet::factory()->create(['user_id' => User::factory()->create()->id, 'name' => 'Someone Else']);

        $token = $this->connect($user)['access_token'];
        $this->app['auth']->forgetGuards();

        $this->withToken($token)
            ->postJson('/mcp', [
                'jsonrpc' => '2.0',
                'method' => 'tools/call',
                'params' => ['name' => 'list-wallets', 'arguments' => (object) []],
                'id' => 1,
            ])
            ->assertOk()
            ->assertSee('Mobile Money')
            ->assertDontSee('Someone Else');
    }

    public function test_a_disconnected_app_loses_access(): void
    {
        $user = User::factory()->create();
        $tokens = $this->connect($user);
        $clientId = $this->clientId;

        $this->actingAs($user)->deleteJson("/api/v1/oauth/connections/{$clientId}")->assertOk();
        $this->app['auth']->forgetGuards();

        $this->withToken($tokens['access_token'])
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'method' => 'tools/list', 'id' => 1])
            ->assertUnauthorized();
    }

    private function connect(User $user): array
    {
        $this->clientId = $this->postJson('/oauth/register', [
            'redirect_uris' => [self::CLAUDE_CALLBACK],
            'client_name' => 'Claude',
        ])->assertCreated()->json('client_id');

        $verifier = Str::random(64);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        $authorize = $this->get('/oauth/authorize?' . http_build_query([
            'response_type' => 'code',
            'client_id' => $this->clientId,
            'redirect_uri' => self::CLAUDE_CALLBACK,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'state' => 'xyz',
            'resource' => config('client-credentials.authorization_code.audience'),
        ]))->assertRedirect();

        $this->assertStringStartsWith(config('client-credentials.authorization_code.consent_url'), $authorize->headers->get('Location'));

        $approval = $this->actingAs($user)
            ->postJson('/api/v1/oauth/authorization-requests/' . $this->pendingId($authorize) . '/approve')
            ->assertOk();

        parse_str(parse_url($approval->json('data.redirect_to'), PHP_URL_QUERY), $query);
        $this->app['auth']->forgetGuards();

        return $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $this->clientId,
            'redirect_uri' => self::CLAUDE_CALLBACK,
            'code' => $query['code'],
            'code_verifier' => $verifier,
        ])->assertOk()->json();
    }

    private function pendingId(TestResponse $response): string
    {
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);

        return $query['authorization_request'];
    }
}
