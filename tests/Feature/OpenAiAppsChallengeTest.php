<?php

namespace Tests\Feature;

use Tests\TestCase;

class OpenAiAppsChallengeTest extends TestCase
{
    public function test_the_challenge_returns_only_the_configured_token(): void
    {
        config(['services.openai.apps_challenge' => 'challenge-token']);

        $response = $this->get('/.well-known/openai-apps-challenge')->assertOk();

        $this->assertSame('challenge-token', $response->getContent());
        $this->assertStringStartsWith('text/plain', $response->headers->get('Content-Type'));
    }

    public function test_the_challenge_is_missing_until_a_token_is_set(): void
    {
        config(['services.openai.apps_challenge' => null]);

        $this->get('/.well-known/openai-apps-challenge')->assertNotFound();
    }
}
