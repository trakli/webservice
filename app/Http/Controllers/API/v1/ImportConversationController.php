<?php

namespace App\Http\Controllers\API\v1;

use App\Http\Controllers\API\ApiController;
use App\Models\AgentProposedAction;
use App\Services\ImportConversation;
use App\Services\ImportReviewService;
use App\Services\ProposedActionExecutor;
use Whilesmart\Conversations\Models\Conversation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;
use Whilesmart\Conversations\Models\Message;

#[OA\Tag(name: 'Import conversation', description: 'Talk to the assistant about one import while reviewing it')]
class ImportConversationController extends ApiController
{
    public function __construct(private ImportConversation $conversations)
    {
    }

    #[OA\Get(
        path: '/import/sessions/{id}/conversation',
        summary: 'The conversation an import owns, oldest message first',
        tags: ['Import conversation'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Conversation id and messages'),
            new OA\Response(response: 404, description: 'Not found'),
        ]
    )]
    public function show(Request $request, string $sessionId): JsonResponse
    {
        $session = $request->user()->importSessions()->findOrFail($sessionId);
        $conversation = $session->conversation;

        return $this->success([
            'id' => $conversation?->id,
            'messages' => $conversation === null ? [] : $conversation->messages()->orderBy('id')->get()
                ->map(fn (Message $message) => $this->conversations->present($message))->all(),
        ]);
    }

    #[OA\Post(
        path: '/import/sessions/{id}/conversation/messages',
        summary: 'Ask the assistant to change this import',
        tags: ['Import conversation'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['content'],
            properties: [new OA\Property(property: 'content', type: 'string', maxLength: 2000)]
        )),
        responses: [
            new OA\Response(response: 202, description: 'Message saved and the reply queued'),
            new OA\Response(response: 422, description: 'The import is not ready for review'),
        ]
    )]
    public function ask(Request $request, string $sessionId): JsonResponse
    {
        $data = $request->validate(['content' => 'required|string|max:2000']);
        $session = $request->user()->importSessions()->findOrFail($sessionId);
        if ($session->status !== 'ready') {
            return $this->failure(__('The assistant can work on this import once its rows are ready.'), 422);
        }
        $reply = $this->conversations->ask(
            $session,
            $request->user(),
            $data['content'],
            $request->header('Accept-Language') ?? app()->getLocale(),
        );

        return $this->success($this->conversations->present($reply), __('Reply queued.'), 202);
    }

    #[OA\Post(
        path: '/import/sessions/{id}/replies/{reply}/changes/{change}/undo',
        summary: 'Undo one batch of assistant edits on an import review',
        description: 'Rows edited again after the batch keep their newer values and are reported as kept.',
        tags: ['Import conversation'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'reply', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'change', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Rows restored'),
            new OA\Response(response: 404, description: 'Not found'),
            new OA\Response(response: 422, description: 'Already undone or the import is no longer editable'),
        ]
    )]
    public function undo(Request $request, string $sessionId, string $reply, string $change): JsonResponse
    {
        $session = $request->user()->importSessions()->findOrFail($sessionId);
        $result = app(ImportReviewService::class)->undo($session, $request->user(), (int) $reply, (int) $change);

        return $this->success([
            'restored' => $result['restored'],
            'kept' => $result['kept'],
            'suggestions' => $result['session']->suggestions,
            'revision' => $result['session']->revision,
        ]);
    }

    #[OA\Post(
        path: '/import/sessions/{id}/actions/{action}/confirm',
        summary: 'Confirm something the assistant proposed while working on this import',
        tags: ['Import conversation'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'action', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [new OA\Response(response: 200, description: 'Action executed'), new OA\Response(response: 404, description: 'Not found')]
    )]
    public function confirmAction(Request $request, string $sessionId, AgentProposedAction $action, ProposedActionExecutor $executor): JsonResponse
    {
        return app(AiController::class)->confirmActionFrom($request, $this->conversation($request, $sessionId), $action, $executor);
    }

    #[OA\Post(
        path: '/import/sessions/{id}/actions/{action}/reject',
        summary: 'Dismiss something the assistant proposed while working on this import',
        tags: ['Import conversation'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'action', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [new OA\Response(response: 200, description: 'Action dismissed'), new OA\Response(response: 404, description: 'Not found')]
    )]
    public function rejectAction(Request $request, string $sessionId, AgentProposedAction $action): JsonResponse
    {
        return app(AiController::class)->rejectActionFrom($request, $this->conversation($request, $sessionId), $action);
    }

    #[OA\Post(
        path: '/import/sessions/{id}/actions/batches/{batch}/confirm',
        summary: 'Confirm a batch the assistant proposed while working on this import',
        tags: ['Import conversation'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'batch', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [new OA\Response(response: 200, description: 'Batch processed'), new OA\Response(response: 404, description: 'Not found')]
    )]
    public function confirmBatch(Request $request, string $sessionId, string $batch, ProposedActionExecutor $executor): JsonResponse
    {
        return app(AiController::class)->confirmActionBatchFrom($request, $this->conversation($request, $sessionId), $batch, $executor);
    }

    #[OA\Post(
        path: '/import/sessions/{id}/actions/batches/{batch}/reject',
        summary: 'Dismiss a batch the assistant proposed while working on this import',
        tags: ['Import conversation'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'batch', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [new OA\Response(response: 200, description: 'Batch dismissed'), new OA\Response(response: 404, description: 'Not found')]
    )]
    public function rejectBatch(Request $request, string $sessionId, string $batch): JsonResponse
    {
        return app(AiController::class)->rejectActionBatchFrom($request, $this->conversation($request, $sessionId), $batch);
    }

    private function conversation(Request $request, string $sessionId): Conversation
    {
        return $request->user()->importSessions()->findOrFail($sessionId)->conversation ?? abort(404);
    }
}
