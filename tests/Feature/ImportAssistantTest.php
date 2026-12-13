<?php

namespace Tests\Feature;

use App\Ai\BlockCollector;
use App\Ai\Tools\Imports\UpdateImportRowsTool;
use App\Jobs\ImportReplyJob;
use App\Models\User;
use App\Services\SuggestionEnricher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use Whilesmart\Agents\ValueObjects\ToolContext;

class ImportAssistantTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->actingAs($this->user);
        Storage::fake('local');
        config(['queue.default' => 'sync']);
        Queue::fake([ImportReplyJob::class]);
        $this->mock(SuggestionEnricher::class, fn ($mock) => $mock->shouldReceive('enrich')->andReturnUsing(fn ($rows) => $rows));
    }

    private function statement(): string
    {
        $xml = simplexml_load_file(base_path('tests/Fixtures/camt053.minimal.xml'));
        $entry = $xml->BkToCstmrStmt->Stmt->Ntry;
        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, ['amount', 'currency', 'type', 'party', 'wallet', 'category', 'description', 'date']);
        $row = [(string) $entry->Amt, (string) $entry->Amt['Ccy'], 'income', (string) $entry->NtryDtls->TxDtls->RltdPties->Dbtr->Nm, '', '', (string) $entry->AddtlNtryInf, (string) $entry->BookgDt->Dt];
        fputcsv($stream, $row);
        fputcsv($stream, $row);
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }

    private function analyze(array $fields = [], ?string $csv = null): array
    {
        $id = $this->post('/api/v1/import/analyze', [
            'file' => UploadedFile::fake()->createWithContent('statement.csv', $csv ?? $this->statement()),
            ...$fields,
        ])->assertOk()->json('data.id');

        return $this->getJson("/api/v1/import/sessions/{$id}")->assertOk()->json('data');
    }

    private function opened(array $session): array
    {
        $opening = $this->conversation($session)['messages'][0];
        \Whilesmart\Agents\Facades\Agents::shouldReceive('stream')->once()
            ->andReturn(\Whilesmart\Agents\ValueObjects\AgentResult::success('Two rows from one statement, neither has a wallet yet.'));
        (new ImportReplyJob($opening['id']))->handle(app(\App\Services\AgentRunner::class));

        return $session;
    }

    private function conversation(array $session): array
    {
        return $this->getJson("/api/v1/import/sessions/{$session['id']}/conversation")->assertOk()->json('data');
    }

    private function assistantEdit(array $session, array $arguments): array
    {
        $reply = $this->postJson("/api/v1/import/sessions/{$session['id']}/conversation/messages", ['content' => 'Fix these rows'])
            ->assertStatus(202)->json('data');
        $collector = new BlockCollector();
        app()->instance(BlockCollector::class, $collector);
        app(UpdateImportRowsTool::class)->handle($arguments, ToolContext::forUser($this->user, null, [
            'import_session_id' => $session['id'],
            'import_reply_id' => $reply['id'],
        ]));

        return $collector->all();
    }

    private function undoUrl(array $block): string
    {
        return "/api/v1/import/sessions/{$block['import_session_id']}/replies/{$block['reply_id']}/changes/{$block['change']}/undo";
    }

    public function test_upload_note_opens_the_import_conversation_and_replies_once_rows_exist(): void
    {
        $session = $this->analyze(['notes' => 'Skip anything marked REVERSAL']);

        $this->assertSame('ready', $session['status']);
        $conversation = $this->conversation($session);
        $this->assertSame($session['conversation_id'], $conversation['id']);
        $this->assertSame(['user', 'assistant'], array_column($conversation['messages'], 'role'));
        $this->assertSame('Skip anything marked REVERSAL', $conversation['messages'][0]['content']);
        $this->assertSame('pending', $conversation['messages'][1]['status']);
        Queue::assertPushed(ImportReplyJob::class, fn ($job) => $job->replyId === $conversation['messages'][1]['id']);
        $this->getJson('/api/v1/import/sessions')->assertOk()->assertJsonPath('data.0.conversation_id', $conversation['id']);
    }

    public function test_upload_note_reply_fails_instead_of_waiting_when_the_file_cannot_be_read(): void
    {
        $session = $this->analyze(['notes' => 'These are my business expenses'], "amount,currency,type,party,wallet,category,description,date\n");

        $this->assertSame('failed', $session['status']);
        $messages = $this->conversation($session)['messages'];
        $this->assertSame(['user', 'assistant'], array_column($messages, 'role'));
        $this->assertSame('failed', $messages[1]['status']);
        $this->assertNotNull($messages[1]['error']);
        Queue::assertNotPushed(ImportReplyJob::class);
    }

    public function test_upload_without_a_note_has_the_assistant_open_the_review(): void
    {
        $session = $this->analyze();

        $messages = $this->conversation($session)['messages'];
        $this->assertSame(['assistant'], array_column($messages, 'role'));
        $this->assertSame('pending', $messages[0]['status']);
        $input = null;
        \Whilesmart\Agents\Facades\Agents::shouldReceive('stream')->once()->andReturnUsing(function ($harness, $given) use (&$input) {
            $input = $given;

            return \Whilesmart\Agents\ValueObjects\AgentResult::success('Ten MoMo rows, none with a category yet.');
        });

        (new ImportReplyJob($messages[0]['id']))->handle(app(\App\Services\AgentRunner::class));

        $this->assertStringContainsString('the user has not said anything yet', $input);
        $this->assertStringContainsString('Statement digest:', $input);
        $this->assertStringContainsString('"rows":2', $input);
        $this->assertSame('Ten MoMo rows, none with a category yet.', $this->conversation($session)['messages'][0]['content']);
    }

    public function test_the_opening_review_cannot_save_a_rule_before_the_user_asks(): void
    {
        $session = $this->analyze();
        $opening = $this->conversation($session)['messages'][0];
        $context = ToolContext::forUser($this->user, 'en', ['import_session_id' => $session['id'], 'import_reply_id' => $opening['id']]);
        $rule = ['kind' => 'instruction', 'instruction' => 'All transactions belong to the MoMo wallet.'];

        $result = app(\App\Ai\Tools\Imports\SaveImportRuleTool::class)->handle($rule, $context);

        $this->assertArrayHasKey('error', $result);
        $this->assertSame([], $this->getJson('/api/v1/import-rules')->assertOk()->json('data'));
    }

    public function test_a_file_that_cannot_be_read_gets_no_opening_review(): void
    {
        $session = $this->analyze([], "amount,currency,type,party,wallet,category,description,date\n");

        $this->assertSame([], $this->conversation($session)['messages']);
        Queue::assertNotPushed(ImportReplyJob::class);
    }

    public function test_an_unreachable_document_reader_is_reported_as_such(): void
    {
        config(['services.document_processor.url' => 'https://reader.test/extract', 'ingester.base_url' => null]);
        \Illuminate\Support\Facades\Http::fake(['https://reader.test/*' => \Illuminate\Support\Facades\Http::failedConnection()]);

        $id = $this->post('/api/v1/import/analyze', ['file' => UploadedFile::fake()->create('MoMo Statement.pdf', 100, 'application/pdf')])
            ->assertOk()->json('data.id');

        $this->getJson("/api/v1/import/sessions/{$id}")->assertOk()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.metadata.error', 'The document reader could not be reached. Try again in a few minutes.');
    }

    public function test_an_import_reports_its_failure_in_the_language_it_was_started_in(): void
    {
        config(['services.document_processor.url' => 'https://reader.test/extract', 'ingester.base_url' => null]);
        \Illuminate\Support\Facades\Http::fake(['https://reader.test/*' => \Illuminate\Support\Facades\Http::failedConnection()]);
        $english = 'The document reader could not be reached. Try again in a few minutes.';

        $id = $this->post('/api/v1/import/analyze', ['file' => UploadedFile::fake()->create('MoMo Statement.pdf', 100, 'application/pdf')], ['Accept-Language' => 'fr'])
            ->assertOk()->json('data.id');

        $error = $this->getJson("/api/v1/import/sessions/{$id}")->assertOk()->json('data.metadata.error');
        $this->assertSame(__($english, [], 'fr'), $error);
        $this->assertNotSame($english, $error);
    }

    public function test_the_assistant_waits_for_the_rows_before_taking_questions(): void
    {
        $session = $this->analyze([], "amount,currency,type,party,wallet,category,description,date\n");

        $this->postJson("/api/v1/import/sessions/{$session['id']}/conversation/messages", ['content' => 'Hello'])->assertUnprocessable();
    }

    public function test_assistant_edit_offers_a_rule_and_can_be_undone_once(): void
    {
        $session = $this->analyze();
        $party = $this->postJson('/api/v1/parties', ['name' => 'Amanda'])->assertCreated()->json('data');
        $counterparty = $session['suggestions'][0]['counterparty'];

        $blocks = $this->assistantEdit($session, ['match' => ['field' => 'counterparty', 'mode' => 'exact', 'pattern' => $counterparty], 'set' => ['party_id' => $party['id']]]);

        $this->assertCount(1, $blocks);
        $this->assertSame('import_change', $blocks[0]['type']);
        $this->assertSame(2, $blocks[0]['changed']);
        $this->assertSame('Amanda', $blocks[0]['set']['party']);
        $this->assertSame(array_column($session['suggestions'], 'id'), array_column($blocks[0]['rows'], 'id'));
        $this->assertSame([['field' => 'party', 'from' => $counterparty, 'to' => 'Amanda']], $blocks[0]['rows'][0]['changes']);
        $this->assertSame($session['suggestions'][0]['description'], $blocks[0]['rows'][0]['description']);
        $this->assertSame(['kind' => 'party_alias', 'match_field' => 'counterparty', 'match_mode' => 'exact', 'pattern' => $counterparty, 'target_type' => 'party', 'target_id' => $party['id']], $blocks[0]['rule']);
        $this->postJson('/api/v1/import-rules', $blocks[0]['rule'])->assertSuccessful();

        $undone = $this->postJson($this->undoUrl($blocks[0]))->assertOk()->json('data');

        $this->assertCount(2, $undone['restored']);
        $this->assertSame([], $undone['kept']);
        $this->assertEquals($session['suggestions'], $this->getJson("/api/v1/import/sessions/{$session['id']}")->json('data.suggestions'));
        $this->postJson($this->undoUrl($blocks[0]))->assertUnprocessable();
    }

    public function test_undo_keeps_rows_the_user_edited_after_the_assistant(): void
    {
        $session = $this->analyze();
        $amanda = $this->postJson('/api/v1/parties', ['name' => 'Amanda'])->assertCreated()->json('data');
        $bruno = $this->postJson('/api/v1/parties', ['name' => 'Bruno'])->assertCreated()->json('data');
        [$first, $second] = array_column($session['suggestions'], 'id');
        $block = $this->assistantEdit($session, ['ids' => [$first, $second], 'set' => ['party_id' => $amanda['id']]])[0];
        $this->assertArrayNotHasKey('rule', $block);
        $this->patchJson("/api/v1/import/sessions/{$session['id']}/suggestions", ['changes' => [['ids' => [$first], 'set' => ['party_id' => $bruno['id']]]]])->assertOk();

        $undone = $this->postJson($this->undoUrl($block))->assertOk()->json('data');

        $this->assertSame([$second], $undone['restored']);
        $this->assertSame([$first], $undone['kept']);
        $rows = collect($undone['suggestions'])->keyBy('id');
        $this->assertSame($bruno['id'], $rows[$first]['party_id']);
        $this->assertEquals($session['suggestions'][1], $rows[$second]);
    }

    public function test_another_user_cannot_undo_an_import_change(): void
    {
        $session = $this->analyze();
        $block = $this->assistantEdit($session, ['ids' => [$session['suggestions'][0]['id']], 'set' => ['skip' => true]])[0];

        $this->actingAs(User::factory()->create());

        $this->postJson($this->undoUrl($block))->assertNotFound();
    }

    public function test_a_party_the_assistant_proposes_is_confirmed_inside_the_import_and_it_carries_on(): void
    {
        $session = $this->opened($this->analyze());
        $reply = $this->postJson("/api/v1/import/sessions/{$session['id']}/conversation/messages", ['content' => 'This is my sister Amanda'])
            ->assertStatus(202)->json('data');
        $collector = new BlockCollector();
        app()->instance(BlockCollector::class, $collector);
        $context = ToolContext::forUser($this->user, 'en', ['import_session_id' => $session['id'], 'import_reply_id' => $reply['id']]);

        app(\Whilesmart\Agents\Registries\ToolRegistry::class)->resolve('create_party')->handle(['name' => 'Amanda'], $context);

        $block = $collector->all()[0];
        $this->assertSame('proposed_action', $block['type']);
        $this->assertSame("/api/v1/import/sessions/{$session['id']}/actions/{$block['id']}/confirm", $block['confirm_url']);
        \Whilesmart\Conversations\Models\Message::findOrFail($reply['id'])->update(['metadata' => ['status' => 'completed', 'blocks' => [$block]]]);
        Queue::fake([ImportReplyJob::class]);
        $this->actingAs(User::factory()->create())->postJson($block['confirm_url'])->assertNotFound();

        $this->actingAs($this->user)->postJson($block['confirm_url'])->assertOk();

        $this->assertSame(['Amanda'], $this->user->parties()->pluck('name')->all());
        $messages = $this->conversation($session)['messages'];
        $this->assertSame('executed', $messages[2]['result']['blocks'][0]['status']);
        $this->assertSame('pending', $messages[3]['status']);
        Queue::assertPushed(ImportReplyJob::class, fn ($job) => $job->replyId === $messages[3]['id']);
    }

    public function test_after_a_confirmation_the_assistant_is_told_what_is_done_and_what_still_waits(): void
    {
        $session = $this->opened($this->analyze());
        $reply = $this->postJson("/api/v1/import/sessions/{$session['id']}/conversation/messages", ['content' => 'These are my siblings Amanda and Bruno'])
            ->assertStatus(202)->json('data');
        $collector = new BlockCollector();
        app()->instance(BlockCollector::class, $collector);
        $context = ToolContext::forUser($this->user, 'en', ['import_session_id' => $session['id'], 'import_reply_id' => $reply['id']]);
        $tool = app(\Whilesmart\Agents\Registries\ToolRegistry::class)->resolve('create_party');
        $tool->handle(['name' => 'Amanda'], $context);
        $tool->handle(['name' => 'Bruno'], $context);
        [$amanda, $bruno] = $collector->all();
        \Whilesmart\Conversations\Models\Message::findOrFail($reply['id'])
            ->update(['body' => 'I proposed two new parties.', 'metadata' => ['status' => 'completed', 'blocks' => [$amanda, $bruno]]]);
        $this->postJson($amanda['confirm_url'])->assertOk();
        $carryOn = $this->conversation($session)['messages'][3];
        $input = null;
        \Whilesmart\Agents\Facades\Agents::shouldReceive('stream')->once()->andReturnUsing(function ($harness, $given) use (&$input) {
            $input = $given;

            return \Whilesmart\Agents\ValueObjects\AgentResult::success('Matched the rows to Amanda.');
        });

        (new ImportReplyJob($carryOn['id']))->handle(app(\App\Services\AgentRunner::class));

        $this->assertStringContainsString("Assistant: I proposed two new parties.\n\nUser: These are my siblings Amanda and Bruno", $input);
        $this->assertStringContainsString("Confirmed and done:\n- {$amanda['summary']}", $input);
        $this->assertStringContainsString("Still waiting for the user, so do not propose these again:\n- {$bruno['summary']}", $input);
    }

    public function test_confirming_several_proposals_before_the_assistant_answers_queues_one_reply(): void
    {
        $session = $this->opened($this->analyze());
        $reply = $this->postJson("/api/v1/import/sessions/{$session['id']}/conversation/messages", ['content' => 'These are my siblings Amanda and Bruno'])
            ->assertStatus(202)->json('data');
        $collector = new BlockCollector();
        app()->instance(BlockCollector::class, $collector);
        $context = ToolContext::forUser($this->user, 'en', ['import_session_id' => $session['id'], 'import_reply_id' => $reply['id']]);
        $tool = app(\Whilesmart\Agents\Registries\ToolRegistry::class)->resolve('create_party');
        $tool->handle(['name' => 'Amanda'], $context);
        $tool->handle(['name' => 'Bruno'], $context);
        [$amanda, $bruno] = $collector->all();
        \Whilesmart\Conversations\Models\Message::findOrFail($reply['id'])->update(['metadata' => ['status' => 'completed', 'blocks' => [$amanda, $bruno]]]);
        Queue::fake([ImportReplyJob::class]);

        $this->postJson($amanda['confirm_url'])->assertOk();
        $this->postJson($bruno['confirm_url'])->assertOk();

        $this->assertSame(['assistant', 'user', 'assistant', 'assistant'], array_column($this->conversation($session)['messages'], 'role'));
        Queue::assertPushed(ImportReplyJob::class, 1);
    }
}
