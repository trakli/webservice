<?php

namespace App\Services;

use App\Events\ImportSessionUpdated;
use App\Models\ImportSession;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Whilesmart\Conversations\Models\Message;

class ImportReviewService
{
    public static function rules(): array
    {
        return [
            'amount' => 'nullable|numeric',
            'type' => 'nullable|string|in:income,expense',
            'description' => 'nullable|string',
            'date' => 'nullable|date_format:Y-m-d',
            'fee' => 'nullable|numeric|min:0',
            'wallet_id' => 'nullable|integer|min:1',
            'party_id' => 'nullable|integer|min:1',
            'category_id' => 'nullable|integer|min:1',
            'skip' => 'boolean',
        ];
    }

    public function validateSet(array $set, User $user): array
    {
        if (array_diff(array_keys($set), array_keys(self::rules()))) {
            throw ValidationException::withMessages(['set' => __('Unknown review field.')]);
        }
        $set = Validator::make($set, self::rules())->validate();
        foreach (['wallet', 'party', 'category'] as $type) {
            $key = $type . '_id';
            if (! array_key_exists($key, $set)) {
                continue;
            }
            $target = $set[$key] === null ? null : ImportRuleStore::targetClass($type)::ownedBy($user)->find($set[$key]);
            if ($set[$key] !== null && ! $target) {
                throw ValidationException::withMessages([$key => __('Select a resource belonging to the same owner.')]);
            }
            $set[$type] = $target?->name;
        }

        return $set;
    }

    public function update(ImportSession $session, User $user, array $changes, string $actor, ?array $expected = null): ImportSession
    {
        return $this->apply($session, $user, $changes, $actor, $expected)[0];
    }

    /**
     * Apply an assistant edit and keep the rows it touched, before and after, on the reply that made it.
     *
     * @return array{0: ImportSession, 1: int|null} the session and the change's index on the reply
     */
    public function updateWithHistory(ImportSession $session, User $user, array $changes, string $actor, ?int $replyId, array $summary): array
    {
        return $this->apply($session, $user, $changes, $actor, null, ['reply_id' => $replyId, 'summary' => $summary]);
    }

    /**
     * Restore the rows one assistant edit changed, leaving any the user edited since.
     *
     * @return array{session: ImportSession, restored: list<string>, kept: list<string>}
     */
    public function undo(ImportSession $session, User $user, int $replyId, int $index): array
    {
        $restored = [];
        $kept = [];
        $updated = DB::transaction(function () use ($session, $user, $replyId, $index, &$restored, &$kept) {
            $session = ImportSession::ownedBy($user)->lockForUpdate()->findOrFail($session->id);
            $reply = Message::query()->whereKey($replyId)
                ->where('conversation_id', $session->conversation?->id)
                ->lockForUpdate()->firstOrFail();
            $changes = $reply->metadata['import_changes'] ?? [];
            $change = $changes[$index] ?? abort(404);
            if ($change['undone_at'] !== null) {
                throw ValidationException::withMessages(['change' => __('This change was already undone.')]);
            }
            if ($session->status !== 'ready') {
                throw ValidationException::withMessages(['session' => __('Only ready import sessions can be edited.')]);
            }
            $before = collect($change['rows_before'])->keyBy('id');
            $after = collect($change['rows_after'])->keyBy('id');
            $rows = array_map(function (array $row) use ($before, $after, &$restored, &$kept) {
                if (! $after->has($row['id'])) {
                    return $row;
                }
                // Loose comparison: both sides went through the same JSON column, but key order may differ.
                if ($row == $after->get($row['id'])) {
                    $restored[] = $row['id'];

                    return $before->get($row['id']);
                }
                $kept[] = $row['id'];

                return $row;
            }, $session->suggestions ?? []);
            $session->update(['suggestions' => $rows]);
            $changes[$index]['undone_at'] = now()->toIso8601String();
            $reply->update(['metadata' => [...$reply->metadata, 'import_changes' => $changes]]);

            return $session;
        });
        ImportSessionUpdated::safely($updated->id, $updated->revision, $restored, 'user');

        return ['session' => $updated, 'restored' => $restored, 'kept' => $kept];
    }

    /**
     * @return array{0: ImportSession, 1: int|null}
     */
    private function apply(ImportSession $session, User $user, array $changes, string $actor, ?array $expected, ?array $history = null): array
    {
        $changedIds = [];
        $change = null;
        $updated = DB::transaction(function () use ($session, $user, $changes, $actor, $expected, $history, &$changedIds, &$change) {
            $session = ImportSession::ownedBy($user)->lockForUpdate()->findOrFail($session->id);
            if ($session->status !== 'ready') {
                throw ValidationException::withMessages(['session' => __('Only ready import sessions can be edited.')]);
            }
            $rows = $session->suggestions ?? [];
            $original = collect($rows)->keyBy('id');
            $known = array_column($rows, 'id');
            foreach ($changes as $item) {
                if (array_diff($item['ids'], $known)) {
                    throw ValidationException::withMessages(['ids' => __('Unknown suggestion id.')]);
                }
                $set = $this->validateSet($item['set'], $user);
                foreach ($rows as &$row) {
                    $unchangedSinceRead = $expected === null
                        || (($expected[$row['id']] ?? null) === $row && ($row['edited_by'] ?? null) !== 'user');
                    if (in_array($row['id'], $item['ids'], true) && $unchangedSinceRead) {
                        if (isset($item['matched_rule'])) {
                            $row['matched_rules'][] = $item['matched_rule'];
                        }
                        $changedIds[] = $row['id'];
                        $row = [...$row, ...$set, 'edited_by' => $actor, 'edited_at' => now()->toIso8601String()];
                    }
                }
                unset($row);
            }
            $session->update(['suggestions' => $rows]);

            $changedIds = array_values(array_unique($changedIds));
            if ($history !== null && $history['reply_id'] !== null && $changedIds !== []) {
                $after = collect($session->suggestions)->keyBy('id');
                $change = $this->remember($session, $history['reply_id'], [
                    'rows_before' => array_map(fn ($rowId) => $original->get($rowId), $changedIds),
                    'rows_after' => array_map(fn ($rowId) => $after->get($rowId), $changedIds),
                    'summary' => $history['summary'],
                    'undone_at' => null,
                ]);
            }

            return $session;
        });
        ImportSessionUpdated::safely($updated->id, $updated->revision, $changedIds, $actor);

        return [$updated, $change];
    }

    private function remember(ImportSession $session, int $replyId, array $change): int
    {
        $reply = Message::query()->whereKey($replyId)
            ->where('conversation_id', $session->conversation?->id)
            ->lockForUpdate()->firstOrFail();
        $changes = $reply->metadata['import_changes'] ?? [];
        $changes[] = $change;
        $reply->update(['metadata' => [...($reply->metadata ?? []), 'import_changes' => $changes]]);

        return array_key_last($changes);
    }
}
