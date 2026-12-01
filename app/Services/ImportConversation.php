<?php

namespace App\Services;

use App\Jobs\ImportReplyJob;
use App\Models\ImportSession;
use App\Models\User;
use Whilesmart\Conversations\Enums\MessageDirection;
use Whilesmart\Conversations\Enums\ParticipantRole;
use Whilesmart\Conversations\Models\Conversation;
use Whilesmart\Conversations\Models\Message;

/**
 * The conversation an import owns. The owner's messages are inbound, the assistant's replies outbound;
 * a reply keeps its progress, blocks and undoable edits in its metadata.
 */
class ImportConversation
{
    public const PENDING = 'pending';

    public const PROCESSING = 'processing';

    public const COMPLETED = 'completed';

    public const FAILED = 'failed';

    public function open(ImportSession $session, User $user, ?string $note, string $language): Conversation
    {
        $conversation = new Conversation([
            'channel' => 'import',
            'subject' => $session->file_name,
            'metadata' => ['language' => $language],
        ]);
        $conversation->owner()->associate($user);
        $conversation->conversable()->associate($session);
        $conversation->save();
        $conversation->participants()->create([
            'participant_type' => $user->getMorphClass(),
            'participant_id' => $user->getKey(),
            'role' => ParticipantRole::Member,
            'joined_at' => now(),
        ]);

        if (filled($note)) {
            $this->say($conversation, $user, $note, $language);
        }

        return $conversation;
    }

    public function ask(ImportSession $session, User $user, string $text, string $language): Message
    {
        $conversation = $session->conversation ?? $this->open($session, $user, null, $language);
        $this->say($conversation, $user, $text, $language);

        return $this->queueReply($conversation, $language);
    }

    /**
     * Once analysis has finished, open the review: answer the upload note, or look over the rows unprompted.
     */
    public function resume(ImportSession $session): void
    {
        $conversation = $session->conversation;
        if ($conversation === null) {
            return;
        }
        $messages = $conversation->messages()->orderBy('id')->get();
        if ($messages->contains(fn (Message $message) => $message->direction === MessageDirection::Outbound)) {
            return;
        }
        if ($messages->isEmpty() && $session->status !== 'ready') {
            return;
        }
        $language = $messages->first()?->metadata['language'] ?? $conversation->metadata['language'] ?? app()->getLocale();

        if ($session->status === 'ready') {
            $this->queueReply($conversation, $language);

            return;
        }

        $this->reply($conversation, $language, [
            'status' => self::FAILED,
            'error' => __('The file could not be read, so there are no rows to work on yet.'),
            'completed_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * Let the assistant carry on after the owner confirmed something it needed, such as a new party.
     */
    public function continueAfterAction(Conversation $conversation): void
    {
        $waiting = $conversation->messages()
            ->where('direction', MessageDirection::Outbound)
            ->where('metadata->status', self::PENDING)
            ->exists();
        if ($waiting) {
            return;
        }

        $lastAsked = $conversation->messages()->where('direction', MessageDirection::Inbound)->max('id') ?? 0;
        $repliesSince = $conversation->messages()
            ->where('direction', MessageDirection::Outbound)
            ->where('id', '>', $lastAsked)
            ->count();
        if ($repliesSince >= (int) config('agents.max_continuations', 5)) {
            return;
        }

        $this->queueReply($conversation, $conversation->metadata['language'] ?? app()->getLocale());
    }

    /**
     * @return array<string, mixed>
     */
    public function present(Message $message): array
    {
        $meta = $message->metadata ?? [];
        $inbound = $message->direction === MessageDirection::Inbound;

        return [
            'id' => $message->id,
            'role' => $inbound ? 'user' : 'assistant',
            'content' => $message->body,
            'status' => $inbound ? self::COMPLETED : ($meta['status'] ?? self::PENDING),
            'result' => $inbound ? null : ['source' => 'agent', 'blocks' => $meta['blocks'] ?? []],
            'progress' => $meta['progress'] ?? [],
            'error' => $meta['error'] ?? null,
            'language' => $meta['language'] ?? null,
            'created_at' => $message->created_at?->toIso8601String(),
            'completed_at' => $meta['completed_at'] ?? null,
        ];
    }

    private function say(Conversation $conversation, User $user, string $text, string $language): Message
    {
        $message = new Message([
            'direction' => MessageDirection::Inbound,
            'body' => $text,
            'metadata' => ['language' => $language],
        ]);
        $message->conversation()->associate($conversation);
        $message->author()->associate($user);
        $message->save();

        return $message;
    }

    private function queueReply(Conversation $conversation, string $language): Message
    {
        $reply = $this->reply($conversation, $language, ['status' => self::PENDING]);
        ImportReplyJob::dispatch($reply->id);

        return $reply;
    }

    private function reply(Conversation $conversation, string $language, array $metadata): Message
    {
        return $conversation->messages()->create([
            'direction' => MessageDirection::Outbound,
            'metadata' => ['language' => $language, ...$metadata],
        ]);
    }
}
