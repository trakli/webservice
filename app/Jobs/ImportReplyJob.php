<?php

namespace App\Jobs;

use App\Models\AgentProposedAction;
use App\Models\ImportSession;
use App\Models\User;
use App\Services\AgentRunner;
use App\Services\ImportConversation;
use App\Support\Locale;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;
use Whilesmart\AgentActions\Enums\ActionStatus;
use Whilesmart\Conversations\Enums\MessageDirection;
use Whilesmart\Conversations\Models\Conversation;
use Whilesmart\Conversations\Models\Message;
use Whilesmart\Entitlements\Contracts\Entitlements;

/**
 * Writes the assistant's reply in an import's conversation.
 */
class ImportReplyJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    private const HISTORY = 10;

    private const OPENING = 'The file has just been read and the user has not said anything yet. Open the review from the '
        . 'statement digest below instead of listing every row: say in one sentence what the file holds and what stops it '
        . 'from being imported. Apply only fixes the digest makes obvious, such as the wallet when one of the user\'s '
        . 'wallets clearly matches the statement. For the most frequent counterparties, propose the party or category '
        . 'they need, listing rows only for a counterparty you change. Do not save rules. Ask at most one question.';

    private const DIGEST_COUNTERPARTIES = 10;

    public int $timeout = 240;

    public int $tries = 1;

    public function __construct(public int $replyId)
    {
    }

    public function handle(AgentRunner $runner): void
    {
        $reply = Message::query()->with('conversation')->findOrFail($this->replyId);
        $conversation = $reply->conversation;
        $session = $conversation->conversable;
        $user = $conversation->owner;
        $language = $this->useLanguageOf($reply);
        if (! $session instanceof ImportSession || ! $user instanceof User) {
            $this->finish(['status' => ImportConversation::FAILED, 'error' => __('This conversation is not about an import.')]);

            return;
        }
        $this->finish(['status' => ImportConversation::PROCESSING], false);

        if (app(Entitlements::class)->remaining($user, 'ai_tokens') <= 0) {
            $this->finish(['status' => ImportConversation::COMPLETED], true, __('You have reached your AI usage limit for this period.'));

            return;
        }

        $result = $runner->runTurn(
            $user,
            $language,
            $this->input($reply),
            ['import_session_id' => $session->id, 'import_reply_id' => $reply->id],
            fn (string $label) => $this->step($label),
        );

        if (! ($result['ok'] ?? false)) {
            $this->finish(['status' => ImportConversation::FAILED, 'error' => $result['error'] ?? __('The assistant could not complete the request.')]);

            return;
        }

        $this->finish([
            'status' => ImportConversation::COMPLETED,
            'blocks' => $result['blocks'] ?? [],
            'usage' => $result['usage'] ?? [],
        ], true, $result['text'] ?? '');
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('ImportReplyJob failed', ['message_id' => $this->replyId, 'message' => $exception?->getMessage()]);
        $reply = Message::query()->with('conversation')->find($this->replyId);
        if ($reply !== null) {
            $this->useLanguageOf($reply);
        }
        $this->finish([
            'status' => ImportConversation::FAILED,
            'error' => __('The assistant could not finish this reply. Ask again to retry.'),
        ]);
    }

    private function useLanguageOf(Message $reply): string
    {
        $conversation = $reply->conversation;
        $language = Locale::resolve(
            $reply->metadata['language'] ?? $conversation?->metadata['language'] ?? null,
            $conversation?->owner,
        );
        app()->setLocale($language);

        return $language;
    }

    private function input(Message $reply): string
    {
        $conversation = $reply->conversation;
        $messages = $conversation->messages()
            ->where('id', '<', $reply->id)
            ->whereNotNull('body')
            ->orderBy('id')
            ->get();
        $asked = $messages->last(fn (Message $message) => $message->direction === MessageDirection::Inbound);
        $earlier = $messages
            ->filter(fn (Message $message) => $message->id !== $asked?->id)
            ->take(-self::HISTORY)
            ->map(fn (Message $message) => ($message->direction === MessageDirection::Inbound ? 'User' : 'Assistant')
                . ': ' . trim((string) $message->body));

        if ($asked === null) {
            return self::OPENING . "\n\nStatement digest:\n" . json_encode($this->digest($conversation->conversable));
        }

        $parts = $earlier->isEmpty() ? [] : ["Conversation so far:\n" . $earlier->implode("\n")];
        $parts[] = 'User: ' . trim((string) $asked->body);

        if ($messages->last()?->direction === MessageDirection::Outbound) {
            $parts[] = $this->carryOn($conversation);
        }

        return implode("\n\n", $parts);
    }

    /**
     * What the statement holds at a glance, so the opening review needs no full row listing.
     */
    private function digest(ImportSession $session): array
    {
        $rows = collect($session->suggestions ?? []);
        $dates = $rows->pluck('date')->filter()->sort()->values();

        return [
            'rows' => $rows->count(),
            'from' => $dates->first(),
            'to' => $dates->last(),
            'currencies' => $rows->countBy(fn ($row) => $row['currency'] ?? 'unknown')->all(),
            'types' => $rows->countBy(fn ($row) => $row['type'] ?? 'unknown')->all(),
            'skipped' => $rows->where('skip', true)->count(),
            'without' => collect(['party', 'category', 'wallet'])
                ->mapWithKeys(fn ($type) => [$type => $rows->filter(fn ($row) => empty($row[$type . '_id']))->count()])->all(),
            'top_counterparties' => $rows->groupBy(fn ($row) => $row['counterparty'] ?? $row['party'] ?? $row['description'] ?? '')
                ->map(fn ($group, $name) => ['name' => $name, 'rows' => $group->count(), 'total' => round($group->sum('amount'), 2)])
                ->sortByDesc('rows')->take(self::DIGEST_COUNTERPARTIES)->values()->all(),
        ];
    }

    /**
     * After the owner confirms something the assistant proposed, say what is settled and what is still waiting,
     * so the assistant finishes the request instead of proposing the same records again.
     */
    private function carryOn(Conversation $conversation): string
    {
        $actions = AgentProposedAction::query()
            ->where('source_type', $conversation->getMorphClass())
            ->where('source_id', $conversation->getKey())
            ->whereIn('status', [ActionStatus::Executed, ActionStatus::Proposed])
            ->orderBy('id')
            ->get();
        $summaries = fn (ActionStatus $status) => $actions->where('status', $status)->pluck('summary')
            ->map(fn (string $summary) => "- {$summary}")->implode("\n");

        $lines = ['The user confirmed some of what you proposed. Carry on with their request using what now exists.'];
        $done = $summaries(ActionStatus::Executed);
        $waiting = $summaries(ActionStatus::Proposed);
        if ($done !== '') {
            $lines[] = "Confirmed and done:\n{$done}";
        }
        if ($waiting !== '') {
            $lines[] = "Still waiting for the user, so do not propose these again:\n{$waiting}";
        }

        return implode("\n", $lines);
    }

    private function step(string $label): void
    {
        $reply = Message::query()->findOrFail($this->replyId);
        $progress = $reply->metadata['progress'] ?? [];
        if (end($progress) === $label) {
            return;
        }
        $progress[] = $label;
        $reply->update(['metadata' => [...$reply->metadata, 'progress' => $progress]]);
    }

    /**
     * Reload before writing: the import tools add undoable edits to this reply while the agent runs.
     */
    private function finish(array $metadata, bool $done = true, ?string $body = null): void
    {
        $reply = Message::query()->find($this->replyId);
        if ($reply === null) {
            return;
        }
        $changes = ['metadata' => [...($reply->metadata ?? []), ...$metadata,
            ...($done ? ['completed_at' => now()->toIso8601String()] : [])]];
        if ($body !== null) {
            $changes['body'] = $body;
        }
        $reply->update($changes);
    }
}
