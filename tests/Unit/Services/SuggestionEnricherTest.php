<?php

namespace Tests\Unit\Services;

use App\Models\User;
use App\Services\SuggestionEnricher;
use App\Types\TransactionSuggestion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\Usage;
use Tests\TestCase;

class SuggestionEnricherTest extends TestCase
{
    use RefreshDatabase;

    private SuggestionEnricher $enricher;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enricher = new SuggestionEnricher();
        $this->user = User::factory()->create();
    }

    private function reply(string $text): TextResponse
    {
        return new TextResponse(
            steps: collect([]),
            text: $text,
            finishReason: FinishReason::Stop,
            toolCalls: [],
            toolResults: [],
            usage: new Usage(0, 0),
            meta: new Meta('fake', 'fake'),
            messages: collect([]),
        );
    }

    public function test_a_long_statement_is_enriched_in_batches_and_a_failed_batch_keeps_only_its_rows(): void
    {
        $rows = array_map(fn ($i) => new TransactionSuggestion(amount: 100 + $i, currency: 'UBA', type: 'expense', description: "BANK TO PUSH {$i}"), range(1, 45));
        $first = array_fill(0, 40, ['party' => 'UBA', 'currency' => null]);
        $first[0]['currency'] = 'XAF';
        $fake = Prism::fake([
            $this->reply(json_encode(['transactions' => $first, 'proposed_rules' => []])),
            $this->reply('not json'),
        ]);

        $result = $this->enricher->enrich($rows, $this->user);

        $fake->assertCallCount(2);
        $this->assertCount(45, $result);
        $this->assertSame('UBA', $result[0]->party);
        $this->assertSame('XAF', $result[0]->currency);
        $this->assertNull($result[1]->currency);
        $this->assertSame('BANK TO PUSH 41', $result[40]->description);
        $this->assertNull($result[40]->party);
    }

    public function test_the_model_sees_no_currency_for_a_word_that_is_not_one(): void
    {
        $fake = Prism::fake([$this->reply(json_encode(['transactions' => [['currency' => 'XAF']], 'proposed_rules' => []]))]);

        $result = $this->enricher->enrich([new TransactionSuggestion(amount: 5000, currency: 'OUT', type: 'expense', description: 'CASH OUT')], $this->user);

        $fake->assertRequest(fn ($requests) => $this->assertStringContainsString('"currency":null', $requests[0]->prompt()));
        $this->assertSame('XAF', $result[0]->currency);
    }

    public function test_names_the_model_picks_are_linked_to_the_users_records(): void
    {
        $wallet = $this->user->wallets()->create(['name' => 'MoMo', 'currency' => 'XAF', 'type' => 'mobile']);
        $household = $this->user->categories()->create(['name' => 'Household', 'type' => 'expense']);
        $this->user->categories()->create(['name' => 'Household', 'type' => 'income']);
        Prism::fake([$this->reply(json_encode(['transactions' => [
            ['wallet' => 'momo', 'category' => 'Household', 'party' => 'Nobody'],
        ], 'proposed_rules' => []]))]);

        $result = $this->enricher->enrich([new TransactionSuggestion(amount: 15000, currency: 'XAF', type: 'expense', description: 'ENEO')], $this->user);

        $this->assertSame($wallet->id, $result[0]->walletId);
        $this->assertSame($household->id, $result[0]->categoryId);
        $this->assertNull($result[0]->partyId);
        $this->assertSame('Nobody', $result[0]->party);
    }

    public function test_empty_suggestions_returns_empty(): void
    {
        $result = $this->enricher->enrich([], $this->user);

        $this->assertIsArray($result);
        $this->assertEmpty($result);
    }

    public function test_object_response_preserves_pins_and_original_extraction_fields(): void
    {
        Prism::fake([
            new TextResponse(
                steps: collect([]),
                text: json_encode(['transactions' => [['party' => 'Different', 'note_applied' => true]], 'proposed_rules' => []]),
                finishReason: FinishReason::Stop,
                toolCalls: [],
                toolResults: [],
                usage: new Usage(0, 0),
                meta: new Meta('fake', 'fake'),
                messages: collect([]),
            ),
        ]);
        $original = new TransactionSuggestion(
            amount: 2000,
            currency: 'XAF',
            type: 'expense',
            party: 'Amanda',
            partyId: 12,
            fee: 8,
            tax: 0,
            reference: '00000000001',
            skip: true,
            matchedRules: [['rule_id' => 1, 'kind' => 'party_alias', 'pattern' => 'AMANDA', 'target_name' => 'Amanda']],
        );
        $result = $this->enricher->enrich([$original], $this->user);
        $this->assertSame('Amanda', $result[0]->party);
        $this->assertSame(12, $result[0]->partyId);
        $this->assertSame(8.0, $result[0]->fee);
        $this->assertSame('00000000001', $result[0]->reference);
        $this->assertTrue($result[0]->skip);
        $this->assertFalse($result[0]->noteApplied);
        $this->assertSame($original->matchedRules, $result[0]->matchedRules);
        $this->assertSame($original->toArray(), TransactionSuggestion::fromArray($original->toArray())->toArray());
    }

    public function test_legacy_bare_array_enrichment_merges_wallet_category_party_from_llm(): void
    {
        $this->user->wallets()->create([
            'name' => 'Main Checking',
            'currency' => 'USD',
            'type' => 'bank',
        ]);
        $this->user->categories()->create([
            'name' => 'Groceries',
            'type' => 'expense',
        ]);
        $this->user->parties()->create([
            'name' => 'SuperMart',
            'type' => 'business',
        ]);

        $llmResponse = json_encode([
            [
                'wallet' => 'Main Checking',
                'category' => 'Groceries',
                'party' => 'SuperMart',
                'type' => 'expense',
                'description' => 'Weekly groceries',
            ],
        ]);

        Prism::fake([
            new TextResponse(
                steps: collect([]),
                text: $llmResponse,
                finishReason: FinishReason::Stop,
                toolCalls: [],
                toolResults: [],
                usage: new Usage(0, 0),
                meta: new Meta('fake', 'fake'),
                messages: collect([]),
            ),
        ]);

        $suggestions = [
            new TransactionSuggestion(
                amount: 55.00,
                currency: 'USD',
                type: 'expense',
                party: 'SUPRMRT #123',
                description: 'SUPRMRT #123 Purchase',
                date: '2025-01-15',
                confidence: 0.8,
            ),
        ];

        $result = $this->enricher->enrich($suggestions, $this->user);

        $this->assertCount(1, $result);
        $this->assertEquals('Main Checking', $result[0]->wallet);
        $this->assertEquals('Groceries', $result[0]->category);
        $this->assertEquals('SuperMart', $result[0]->party);
        $this->assertEquals('Weekly groceries', $result[0]->description);
    }

    public function test_enrichment_preserves_original_dates_and_amounts(): void
    {
        $this->user->wallets()->create([
            'name' => 'Wallet',
            'currency' => 'USD',
            'type' => 'cash',
        ]);

        $llmResponse = json_encode([
            [
                'wallet' => 'Wallet',
                'category' => 'Food',
                'party' => 'Store',
                'type' => 'expense',
                'description' => 'Cleaned description',
            ],
        ]);

        Prism::fake([
            new TextResponse(
                steps: collect([]),
                text: $llmResponse,
                finishReason: FinishReason::Stop,
                toolCalls: [],
                toolResults: [],
                usage: new Usage(0, 0),
                meta: new Meta('fake', 'fake'),
                messages: collect([]),
            ),
        ]);

        $suggestions = [
            new TransactionSuggestion(
                amount: 99.99,
                currency: 'EUR',
                date: '2025-03-20',
                confidence: 0.9,
                documentType: 'csv',
            ),
        ];

        $result = $this->enricher->enrich($suggestions, $this->user);

        $this->assertCount(1, $result);
        $this->assertEquals(99.99, $result[0]->amount);
        $this->assertEquals('USD', $result[0]->currency);
        $this->assertEquals('2025-03-20', $result[0]->date);
        $this->assertEquals(0.9, $result[0]->confidence);
        $this->assertEquals('csv', $result[0]->documentType);
    }

    public function test_graceful_handling_when_llm_fails(): void
    {
        $this->user->wallets()->create([
            'name' => 'Wallet',
            'currency' => 'USD',
            'type' => 'cash',
        ]);

        // Fake Prism to throw an exception
        Prism::fake([]);

        // The fake with empty responses will return an empty text, which will
        // fail JSON parsing. Let's instead make the LLM return invalid JSON.
        Prism::fake([
            new TextResponse(
                steps: collect([]),
                text: 'THIS IS NOT JSON',
                finishReason: FinishReason::Stop,
                toolCalls: [],
                toolResults: [],
                usage: new Usage(0, 0),
                meta: new Meta('fake', 'fake'),
                messages: collect([]),
            ),
        ]);

        $suggestions = [
            new TransactionSuggestion(
                amount: 50.00,
                currency: 'USD',
                type: 'expense',
                party: 'Original Party',
                description: 'Original description',
                date: '2025-01-01',
            ),
        ];

        $result = $this->enricher->enrich($suggestions, $this->user);

        $this->assertCount(1, $result);
        $this->assertEquals('Original Party', $result[0]->party);
        $this->assertEquals('Original description', $result[0]->description);
        $this->assertEquals(50.00, $result[0]->amount);
    }

    public function test_llm_response_count_mismatch_returns_originals(): void
    {
        $this->user->wallets()->create([
            'name' => 'Wallet',
            'currency' => 'USD',
            'type' => 'cash',
        ]);

        // LLM returns 1 item but we send 2 suggestions
        $llmResponse = json_encode([
            [
                'wallet' => 'Wallet',
                'category' => 'Food',
                'party' => 'Store',
                'type' => 'expense',
                'description' => 'Desc',
            ],
        ]);

        Prism::fake([
            new TextResponse(
                steps: collect([]),
                text: $llmResponse,
                finishReason: FinishReason::Stop,
                toolCalls: [],
                toolResults: [],
                usage: new Usage(0, 0),
                meta: new Meta('fake', 'fake'),
                messages: collect([]),
            ),
        ]);

        $suggestions = [
            new TransactionSuggestion(
                amount: 10.00,
                currency: 'USD',
                type: 'expense',
                description: 'First',
                date: '2025-01-01',
            ),
            new TransactionSuggestion(
                amount: 20.00,
                currency: 'USD',
                type: 'expense',
                description: 'Second',
                date: '2025-01-02',
            ),
        ];

        $result = $this->enricher->enrich($suggestions, $this->user);

        $this->assertCount(2, $result);
        $this->assertEquals('First', $result[0]->description);
        $this->assertEquals('Second', $result[1]->description);
    }

    public function test_enrichment_with_no_user_entities_still_calls_llm(): void
    {
        // User has no wallets, categories, or parties
        $llmResponse = json_encode([
            [
                'wallet' => 'Personal Wallet',
                'category' => 'Dining',
                'party' => 'Restaurant',
                'type' => 'expense',
                'description' => 'Dinner',
            ],
        ]);

        Prism::fake([
            new TextResponse(
                steps: collect([]),
                text: $llmResponse,
                finishReason: FinishReason::Stop,
                toolCalls: [],
                toolResults: [],
                usage: new Usage(0, 0),
                meta: new Meta('fake', 'fake'),
                messages: collect([]),
            ),
        ]);

        $suggestions = [
            new TransactionSuggestion(
                amount: 30.00,
                currency: 'USD',
                description: 'DNR at rest',
                date: '2025-02-01',
            ),
        ];

        $result = $this->enricher->enrich($suggestions, $this->user);

        $this->assertCount(1, $result);
        $this->assertEquals('Personal Wallet', $result[0]->wallet);
        $this->assertEquals('Dining', $result[0]->category);
        $this->assertEquals('expense', $result[0]->type);
    }

    public function test_document_context_corrects_account_number_mistaken_for_amount(): void
    {
        $this->user->wallets()->create([
            'name' => 'MoMo',
            'currency' => 'GHS',
            'type' => 'mobile',
        ]);

        // The reviewer, given the source document, replaces the account-number
        // amount with the real transaction value and echoes date/currency.
        $llmResponse = json_encode([
            [
                'wallet' => 'MoMo',
                'category' => null,
                'party' => 'Airtime',
                'type' => 'expense',
                'description' => 'Airtime purchase',
                'amount' => 25.00,
                'currency' => 'GHS',
                'date' => '2025-03-16',
            ],
        ]);

        Prism::fake([
            new TextResponse(
                steps: collect([]),
                text: $llmResponse,
                finishReason: FinishReason::Stop,
                toolCalls: [],
                toolResults: [],
                usage: new Usage(0, 0),
                meta: new Meta('fake', 'fake'),
                messages: collect([]),
            ),
        ]);

        // Parsed amount is actually an account number picked from the statement.
        $suggestions = [
            new TransactionSuggestion(
                amount: 244123456.0,
                currency: 'GHS',
                type: 'expense',
                description: 'Airtime purchase',
                date: '2025-03-16',
                confidence: 0.8,
            ),
        ];

        $context = "2025-03-16\nAirtime purchase to 0244123456\nAmount: GHS 25.00";

        $result = $this->enricher->enrich($suggestions, $this->user, $context);

        $this->assertCount(1, $result);
        $this->assertEquals(25.00, $result[0]->amount);
        $this->assertEquals('GHS', $result[0]->currency);
        $this->assertEquals('2025-03-16', $result[0]->date);
    }

    public function test_invalid_corrected_amount_falls_back_to_original(): void
    {
        $this->user->wallets()->create([
            'name' => 'MoMo',
            'currency' => 'GHS',
            'type' => 'mobile',
        ]);

        // LLM returns a non-numeric amount and a malformed date; both must be
        // ignored in favour of the originally parsed values.
        $llmResponse = json_encode([
            [
                'wallet' => 'MoMo',
                'category' => null,
                'party' => null,
                'type' => 'expense',
                'description' => 'Groceries',
                'amount' => 'not-a-number',
                'currency' => 'GH',
                'date' => 'March 16',
            ],
        ]);

        Prism::fake([
            new TextResponse(
                steps: collect([]),
                text: $llmResponse,
                finishReason: FinishReason::Stop,
                toolCalls: [],
                toolResults: [],
                usage: new Usage(0, 0),
                meta: new Meta('fake', 'fake'),
                messages: collect([]),
            ),
        ]);

        $suggestions = [
            new TransactionSuggestion(
                amount: 42.50,
                currency: 'GHS',
                type: 'expense',
                description: 'Groceries',
                date: '2025-03-16',
                confidence: 0.8,
            ),
        ];

        $result = $this->enricher->enrich($suggestions, $this->user, 'some document text');

        $this->assertCount(1, $result);
        $this->assertEquals(42.50, $result[0]->amount);
        $this->assertEquals('GHS', $result[0]->currency);
        $this->assertEquals('2025-03-16', $result[0]->date);
    }

    public function test_enrichment_strips_markdown_fences_from_llm_response(): void
    {
        $this->user->wallets()->create([
            'name' => 'Wallet',
            'currency' => 'USD',
            'type' => 'cash',
        ]);

        $llmResponse = "```json\n".json_encode([
            [
                'wallet' => 'Wallet',
                'category' => 'Travel',
                'party' => 'Airlines',
                'type' => 'expense',
                'description' => 'Flight ticket',
            ],
        ])."\n```";

        Prism::fake([
            new TextResponse(
                steps: collect([]),
                text: $llmResponse,
                finishReason: FinishReason::Stop,
                toolCalls: [],
                toolResults: [],
                usage: new Usage(0, 0),
                meta: new Meta('fake', 'fake'),
                messages: collect([]),
            ),
        ]);

        $suggestions = [
            new TransactionSuggestion(
                amount: 500.00,
                currency: 'USD',
                description: 'AIRLINE TKT',
                date: '2025-04-01',
            ),
        ];

        $result = $this->enricher->enrich($suggestions, $this->user);

        $this->assertCount(1, $result);
        $this->assertEquals('Wallet', $result[0]->wallet);
        $this->assertEquals('Flight ticket', $result[0]->description);
    }
}
