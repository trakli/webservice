<?php

namespace Tests\Unit\Services\DocumentProcessors;

use App\Models\User;
use App\Services\DocumentProcessors\RemoteDocumentProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\Usage;
use Tests\TestCase;

class RemoteDocumentProcessorTest extends TestCase
{
    use RefreshDatabase;

    private RemoteDocumentProcessor $processor;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->processor = new RemoteDocumentProcessor();
        $this->user = User::factory()->create();
    }

    /**
     * In text_block mode the header-aware structurer runs first; fake it to
     * return nothing so these tests exercise the positional fallback path.
     */
    private function fakeStructurerReturnsNothing(): void
    {
        Prism::fake([
            new TextResponse(
                steps: collect([]),
                text: '[]',
                finishReason: FinishReason::Stop,
                toolCalls: [],
                toolResults: [],
                usage: new Usage(0, 0),
                meta: new Meta('fake', 'fake'),
                messages: collect([]),
            ),
        ]);
    }

    public function test_supports_returns_false_when_no_url_configured(): void
    {
        config(['services.document_processor.url' => null]);

        $this->assertFalse($this->processor->supports('application/pdf', 'pdf'));
        $this->assertFalse($this->processor->supports('image/png', 'png'));
    }

    public function test_supports_returns_true_for_pdf_when_url_configured(): void
    {
        config(['services.document_processor.url' => 'https://example.com/parse']);

        $this->assertTrue($this->processor->supports('application/pdf', 'pdf'));
    }

    public function test_supports_returns_true_for_image_when_url_configured(): void
    {
        config(['services.document_processor.url' => 'https://example.com/parse']);

        $this->assertTrue($this->processor->supports('image/png', 'png'));
        $this->assertTrue($this->processor->supports('image/jpeg', 'jpg'));
        $this->assertTrue($this->processor->supports('image/jpeg', 'jpeg'));
        $this->assertTrue($this->processor->supports('image/tiff', 'tiff'));
    }

    public function test_supports_returns_false_for_unsupported_type_even_with_url(): void
    {
        config(['services.document_processor.url' => 'https://example.com/parse']);

        $this->assertFalse($this->processor->supports('text/plain', 'txt'));
        $this->assertFalse($this->processor->supports('text/csv', 'csv'));
    }

    public function test_process_returns_empty_when_no_url_configured(): void
    {
        config(['services.document_processor.url' => null]);

        $file = UploadedFile::fake()->create('doc.pdf', 100, 'application/pdf');

        $result = $this->processor->process($file, $this->user);

        $this->assertIsArray($result);
        $this->assertEmpty($result);
    }

    public function test_parse_response_in_fields_mode(): void
    {
        config([
            'services.document_processor.url' => 'https://example.com/parse',
            'services.document_processor.auth_type' => 'apikey',
            'services.document_processor.auth_credentials' => 'test-key-123',
            'services.document_processor.auth_header' => 'X-API-Key',
            'services.document_processor.response_mapping' => [
                'mode' => 'fields',
                'transactions_path' => 'transactions',
                'date_field' => 'date',
                'description_field' => 'description',
                'amount_field' => 'amount',
                'currency_field' => 'currency',
            ],
        ]);

        Http::fake([
            'https://example.com/parse' => Http::response([
                'transactions' => [
                    [
                        'date' => '2025-01-15',
                        'description' => 'Coffee Shop',
                        'amount' => -5.50,
                        'currency' => 'USD',
                    ],
                    [
                        'date' => '2025-01-16',
                        'description' => 'Salary deposit',
                        'amount' => 3000.00,
                        'currency' => 'USD',
                    ],
                ],
            ], 200),
        ]);

        $file = UploadedFile::fake()->create('statement.pdf', 100, 'application/pdf');

        $result = $this->processor->process($file, $this->user);

        $this->assertCount(2, $result);

        $this->assertEquals(5.50, $result[0]->amount);
        $this->assertEquals('expense', $result[0]->type);
        $this->assertEquals('USD', $result[0]->currency);
        $this->assertEquals('Coffee Shop', $result[0]->description);
        $this->assertEquals('2025-01-15', $result[0]->date);
        $this->assertEquals('remote', $result[0]->documentType);

        $this->assertEquals(3000.00, $result[1]->amount);
        $this->assertEquals('income', $result[1]->type);
    }

    public function test_parse_response_in_text_block_mode(): void
    {
        $this->fakeStructurerReturnsNothing();

        config([
            'services.document_processor.url' => 'https://example.com/parse',
            'services.document_processor.auth_type' => 'none',
            'services.document_processor.response_mapping' => [
                'mode' => 'text_block',
                'transactions_path' => 'elements',
                'content_field' => 'content',
                'filter' => ['key' => 'subtype', 'value' => 'paragraph'],
                'line_mapping' => [
                    'date' => 0,
                    'description' => 1,
                    'amount' => 2,
                    'currency' => 3,
                ],
            ],
        ]);

        Http::fake([
            'https://example.com/parse' => Http::response([
                'elements' => [
                    [
                        'subtype' => 'paragraph',
                        'content' => "2025-03-15\nCard charge (Netflix)\n-15.99\nUSD",
                    ],
                    [
                        'subtype' => 'header',
                        'content' => 'Bank Statement',
                    ],
                    [
                        'subtype' => 'paragraph',
                        'content' => "2025-03-16\nDirect deposit\n2500.00\nUSD",
                    ],
                ],
            ], 200),
        ]);

        $file = UploadedFile::fake()->create('statement.pdf', 100, 'application/pdf');

        $result = $this->processor->process($file, $this->user);

        $this->assertCount(2, $result);

        $this->assertEquals(15.99, $result[0]->amount);
        $this->assertEquals('expense', $result[0]->type);
        $this->assertEquals('Netflix', $result[0]->party);
        $this->assertEquals('Card charge (Netflix)', $result[0]->description);
        $this->assertEquals('2025-03-15', $result[0]->date);

        $this->assertEquals(2500.00, $result[1]->amount);
        $this->assertEquals('income', $result[1]->type);
    }

    public function test_normalize_date_strips_commas(): void
    {
        config([
            'services.document_processor.url' => 'https://example.com/parse',
            'services.document_processor.auth_type' => 'none',
            'services.document_processor.response_mapping' => [
                'mode' => 'fields',
                'transactions_path' => 'transactions',
                'date_field' => 'date',
                'amount_field' => 'amount',
            ],
        ]);

        Http::fake([
            'https://example.com/parse' => Http::response([
                'transactions' => [
                    [
                        'date' => '05 Apr, 2024',
                        'amount' => 100.00,
                    ],
                ],
            ], 200),
        ]);

        $file = UploadedFile::fake()->create('receipt.pdf', 100, 'application/pdf');

        $result = $this->processor->process($file, $this->user);

        $this->assertCount(1, $result);
        $this->assertEquals('2024-04-05', $result[0]->date);
    }

    public function test_an_unreachable_reader_is_reported_instead_of_an_empty_document(): void
    {
        config([
            'services.document_processor.url' => 'https://example.com/parse',
            'services.document_processor.auth_type' => 'none',
        ]);

        Http::fake([
            'https://example.com/parse' => Http::response('Internal Server Error', 500),
        ]);

        $file = UploadedFile::fake()->create('bad.pdf', 100, 'application/pdf');

        $this->expectException(\App\Exceptions\DocumentReaderUnavailable::class);

        $this->processor->process($file, $this->user);
    }

    public function test_auth_headers_sent_for_apikey_type(): void
    {
        config([
            'services.document_processor.url' => 'https://example.com/parse',
            'services.document_processor.auth_type' => 'apikey',
            'services.document_processor.auth_credentials' => 'my-secret-key',
            'services.document_processor.auth_header' => 'X-API-Key',
            'services.document_processor.response_mapping' => [
                'mode' => 'fields',
                'transactions_path' => 'transactions',
            ],
        ]);

        Http::fake([
            'https://example.com/parse' => Http::response([
                'transactions' => [],
            ], 200),
        ]);

        $file = UploadedFile::fake()->create('doc.pdf', 100, 'application/pdf');

        $this->processor->process($file, $this->user);

        Http::assertSent(function ($request) {
            return $request->hasHeader('X-API-Key', 'my-secret-key');
        });
    }

    public function test_bearer_auth_type(): void
    {
        config([
            'services.document_processor.url' => 'https://example.com/parse',
            'services.document_processor.auth_type' => 'bearer',
            'services.document_processor.auth_credentials' => 'my-bearer-token',
            'services.document_processor.response_mapping' => [
                'mode' => 'fields',
                'transactions_path' => 'transactions',
            ],
        ]);

        Http::fake([
            'https://example.com/parse' => Http::response([
                'transactions' => [],
            ], 200),
        ]);

        $file = UploadedFile::fake()->create('doc.pdf', 100, 'application/pdf');

        $this->processor->process($file, $this->user);

        Http::assertSent(function ($request) {
            return $request->hasHeader('Authorization', 'Bearer my-bearer-token');
        });
    }

    public function test_skipped_status_transactions_excluded_in_text_block_mode(): void
    {
        $this->fakeStructurerReturnsNothing();

        config([
            'services.document_processor.url' => 'https://example.com/parse',
            'services.document_processor.auth_type' => 'none',
            'services.document_processor.response_mapping' => [
                'mode' => 'text_block',
                'transactions_path' => 'elements',
                'content_field' => 'content',
                'line_mapping' => [
                    'date' => 0,
                    'description' => 1,
                    'amount' => 2,
                    'currency' => 3,
                    'status' => 4,
                ],
            ],
        ]);

        Http::fake([
            'https://example.com/parse' => Http::response([
                'elements' => [
                    [
                        'content' => "2025-01-10\nPayment\n-50.00\nUSD\ncanceled",
                    ],
                    [
                        'content' => "2025-01-11\nDeposit\n100.00\nUSD\ncompleted",
                    ],
                ],
            ], 200),
        ]);

        $file = UploadedFile::fake()->create('stmt.pdf', 100, 'application/pdf');

        $result = $this->processor->process($file, $this->user);

        $this->assertCount(1, $result);
        $this->assertEquals(100.00, $result[0]->amount);
    }

    public function test_leading_zero_account_number_is_not_treated_as_amount(): void
    {
        $this->fakeStructurerReturnsNothing();

        config([
            'services.document_processor.url' => 'https://example.com/parse',
            'services.document_processor.auth_type' => 'none',
            'services.document_processor.response_mapping' => [
                'mode' => 'text_block',
                'transactions_path' => 'elements',
                'content_field' => 'content',
                'line_mapping' => [
                    'date' => 0,
                    'description' => 1,
                    'amount' => 2,
                    'currency' => 3,
                ],
            ],
        ]);

        // First block's "amount" line is really an account/phone number
        // (leading zero, long digit run); the second is a genuine amount.
        Http::fake([
            'https://example.com/parse' => Http::response([
                'elements' => [
                    ['content' => "2025-03-15\nMoMo transfer\n0244123456\nGHS"],
                    ['content' => "2025-03-16\nAirtime purchase\n25.00\nGHS"],
                ],
            ], 200),
        ]);

        $file = UploadedFile::fake()->create('momo.pdf', 100, 'application/pdf');

        $result = $this->processor->process($file, $this->user);

        $this->assertCount(1, $result);
        $this->assertEquals(25.00, $result[0]->amount);
        $this->assertEquals('Airtime purchase', $result[0]->description);
    }

    public function test_last_extraction_context_is_populated_from_response(): void
    {
        config([
            'services.document_processor.url' => 'https://example.com/parse',
            'services.document_processor.auth_type' => 'none',
            'services.document_processor.response_mapping' => [
                'mode' => 'fields',
                'transactions_path' => 'transactions',
            ],
        ]);

        Http::fake([
            'https://example.com/parse' => Http::response([
                'transactions' => [],
                'elements' => [
                    ['content' => 'MoMo transfer to 0244123456 amount GHS 25.00'],
                ],
            ], 200),
        ]);

        $file = UploadedFile::fake()->create('momo.pdf', 100, 'application/pdf');

        $this->processor->process($file, $this->user);

        $context = $this->processor->lastExtractionContext();
        $this->assertNotNull($context);
        $this->assertStringContainsString('GHS 25.00', $context);
    }

    public function test_text_block_mode_uses_header_aware_structurer(): void
    {
        config([
            'services.document_processor.url' => 'https://example.com/parse',
            'services.document_processor.auth_type' => 'none',
            'services.document_processor.response_mapping' => [
                'mode' => 'text_block',
                'transactions_path' => 'elements',
                'content_field' => 'content',
            ],
        ]);

        // A real mashed MoMo row: columns run together, phone code and ids share
        // the line with the amount and fee.
        Http::fake([
            'https://example.com/parse' => Http::response([
                'elements' => [
                    ['content' => "Date & Time Payment Type To/From Account Name Amount Transaction ID Fees Tax Balance Reference\n15 Jun 2026 20:12 MOMO USER +237 600 00 00 01 AMANDA KEMAJOU SAMPLE -2000 00000000001 8.00 XAF 0.00 XAF 5,200 XAF Charges"],
                ],
            ], 200),
        ]);

        // The header-aware structurer resolves the columns.
        Prism::fake([
            new TextResponse(
                steps: collect([]),
                text: json_encode([[
                    'date' => '2026-06-15',
                    'description' => 'MoMo transfer to AMANDA KEMAJOU SAMPLE',
                    'payment_type' => 'MOMO USER',
                    'counterparty_name' => 'AMANDA KEMAJOU SAMPLE',
                    'account' => '+237 600 00 00 01',
                    'amount' => 2000,
                    'direction' => 'expense',
                    'fee' => 8.00,
                    'tax' => 0,
                    'balance' => 5200,
                    'reference' => 'Charges',
                    'currency' => 'XAF',
                ]]),
                finishReason: FinishReason::Stop,
                toolCalls: [],
                toolResults: [],
                usage: new Usage(0, 0),
                meta: new Meta('fake', 'fake'),
                messages: collect([]),
            ),
        ]);

        $file = UploadedFile::fake()->create('momo.pdf', 100, 'application/pdf');

        $result = $this->processor->process($file, $this->user);

        $this->assertCount(1, $result);
        $suggestion = $result[0];
        $this->assertEquals(2000.0, $suggestion->amount);
        $this->assertEquals('expense', $suggestion->type);
        $this->assertEquals('AMANDA KEMAJOU SAMPLE', $suggestion->party);
        $this->assertEquals('+237 600 00 00 01', $suggestion->account);
        $this->assertEquals(8.00, $suggestion->fee);
        $this->assertEquals('XAF', $suggestion->currency);
        $this->assertEquals('2026-06-15', $suggestion->date);
        $this->assertEquals('statement', $suggestion->documentType);
    }

    public function test_llm_fallback_when_mapping_returns_empty(): void
    {
        config([
            'services.document_processor.url' => 'https://example.com/parse',
            'services.document_processor.auth_type' => 'none',
            'services.document_processor.response_mapping' => [
                'mode' => 'fields',
                'transactions_path' => 'transactions',
            ],
        ]);

        Http::fake([
            'https://example.com/parse' => Http::response([
                'transactions' => [],
                'elements' => [
                    ['content' => 'Jan 15, 2025 - Coffee purchase $5.50'],
                ],
            ], 200),
        ]);

        $llmResponse = json_encode([
            [
                'date' => '2025-01-15',
                'description' => 'Coffee purchase',
                'amount' => -5.50,
                'currency' => 'USD',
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

        $file = UploadedFile::fake()->create('receipt.pdf', 100, 'application/pdf');

        $result = $this->processor->process($file, $this->user);

        $this->assertCount(1, $result);
        $this->assertEquals(5.50, $result[0]->amount);
        $this->assertEquals('expense', $result[0]->type);
        $this->assertEquals('llm_fallback', $result[0]->documentType);
    }
}
