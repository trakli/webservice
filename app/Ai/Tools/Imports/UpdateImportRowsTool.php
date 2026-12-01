<?php

namespace App\Ai\Tools\Imports;

use App\Ai\BlockBuilder;
use App\Ai\BlockCollector;
use App\Models\ImportSession;
use App\Services\ImportReviewService;
use Illuminate\Support\Facades\Validator;
use Whilesmart\Agents\Enums\ToolPermission;
use Whilesmart\Agents\ValueObjects\ParameterSpec;
use Whilesmart\Agents\ValueObjects\ToolContext;

class UpdateImportRowsTool extends ImportReviewTool
{
    private const SHOWN_ROWS = 8;

    public function name(): string
    {
        return 'update_import_rows';
    }

    public function description(): string
    {
        return 'Edit draft import rows immediately. This never creates transactions.';
    }

    public function permission(): ToolPermission
    {
        return ToolPermission::WRITE;
    }

    public function parameters(): array
    {
        return [...parent::parameters(),
            ParameterSpec::arrayOf('ids', 'Suggestion ids, or use match', required: false),
            ParameterSpec::object('match', 'Select rows by statement text', [
                ParameterSpec::enum('field', 'Text field', ['description', 'counterparty', 'any']),
                ParameterSpec::enum('mode', 'Matching mode', ['contains', 'exact', 'starts_with']),
                ParameterSpec::string('pattern', 'Text to match'),
            ], false),
            ParameterSpec::object('set', 'Fields to change', [
                ParameterSpec::number('party_id', 'Existing party id', false),
                ParameterSpec::number('category_id', 'Existing category id', false),
                ParameterSpec::number('wallet_id', 'Existing wallet id', false),
                ParameterSpec::string('party', 'Exact existing party name', false),
                ParameterSpec::string('category', 'Exact existing category name', false),
                ParameterSpec::string('wallet', 'Exact existing wallet name', false),
                ParameterSpec::number('amount', 'Amount', false),
                ParameterSpec::number('fee', 'Fee', false),
                ParameterSpec::enum('type', 'Transaction type', ['income', 'expense'], false),
                ParameterSpec::string('date', 'Date as YYYY-MM-DD', false),
                ParameterSpec::string('description', 'Description', false),
                ParameterSpec::boolean('skip', 'Exclude from import', false),
            ]),
        ];
    }

    protected function run(array $arguments, ToolContext $context, ImportSession $session): array
    {
        Validator::make($arguments, [
            'ids' => 'required_without:match|prohibits:match|array|min:1', 'ids.*' => 'required|string',
            'match' => 'required_without:ids|array', 'set' => 'required|array|min:1',
        ])->validate();
        $ids = $arguments['ids'] ?? $this->matchingIds($session->suggestions, $arguments['match']);
        $set = $this->resolveNames($arguments['set'], $context);
        $before = collect($session->suggestions)->keyBy('id');
        [$session, $change] = app(ImportReviewService::class)->updateWithHistory(
            $session,
            $context->user,
            [['ids' => $ids, 'set' => $set]],
            'assistant',
            $context->get('import_reply_id'),
            ['set' => $set, 'match' => $arguments['match'] ?? null],
        );
        $ids = array_values(array_unique($ids));

        if ($ids !== []) {
            $first = collect($session->suggestions)->firstWhere('id', $ids[0]) ?? [];
            app(BlockCollector::class)->add(app(BlockBuilder::class)->importChange(
                $session->id,
                $context->get('import_reply_id'),
                $change,
                count($ids),
                $this->describe($first, $set),
                $this->ruleFor($arguments['match'] ?? null, $set),
                $this->rowChanges($ids, $before->all(), collect($session->suggestions)->keyBy('id')->all()),
            ));
        }

        return ['changed' => count($ids), 'revision' => $session->revision];
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * What changed on each row, shown as names and values rather than ids.
     *
     * @param  list<string>  $ids
     * @param  array<string, array<string, mixed>>  $before
     * @param  array<string, array<string, mixed>>  $after
     * @return list<array<string, mixed>>
     */
    private function rowChanges(array $ids, array $before, array $after): array
    {
        $fields = ['party', 'category', 'wallet', 'type', 'date', 'amount', 'description', 'skip'];
        $rows = [];
        foreach (array_slice($ids, 0, self::SHOWN_ROWS) as $id) {
            $old = $before[$id] ?? [];
            $new = $after[$id] ?? [];
            $changes = [];
            foreach ($fields as $field) {
                $was = $old[$field] ?? null;
                $now = $new[$field] ?? null;
                if ($was != $now) {
                    $changes[] = ['field' => $field, 'from' => $was, 'to' => $now];
                }
            }
            $rows[] = [
                'id' => $id,
                'date' => $new['date'] ?? null,
                'description' => $new['description'] ?? null,
                'amount' => $new['amount'] ?? null,
                'currency' => $new['currency'] ?? null,
                'type' => $new['type'] ?? null,
                'changes' => $changes,
            ];
        }

        return $rows;
    }

    private function describe(array $row, array $set): array
    {
        return array_filter([
            'party' => isset($set['party_id']) ? ($row['party'] ?? null) : null,
            'category' => isset($set['category_id']) ? ($row['category'] ?? null) : null,
            'wallet' => isset($set['wallet_id']) ? ($row['wallet'] ?? null) : null,
            'skip' => $set['skip'] ?? null,
            'type' => $set['type'] ?? null,
            'date' => $set['date'] ?? null,
            'amount' => $set['amount'] ?? null,
            'description' => $set['description'] ?? null,
        ], fn ($value) => $value !== null);
    }

    /**
     * A saved rule can only express one target per pattern, so other edits get no "remember" offer.
     *
     * @return array<string, mixed>|null
     */
    private function ruleFor(?array $match, array $set): ?array
    {
        if ($match === null) {
            return null;
        }
        $base = ['match_field' => $match['field'], 'match_mode' => $match['mode'], 'pattern' => $match['pattern']];
        $targets = array_intersect_key($set, array_flip(['party_id', 'category_id', 'wallet_id']));
        if (($set['skip'] ?? false) === true && $targets === []) {
            return ['kind' => 'skip', ...$base];
        }
        if (count($targets) !== 1 || isset($set['skip'])) {
            return null;
        }
        $type = str_replace('_id', '', array_key_first($targets));
        $kind = ['party' => 'party_alias', 'category' => 'category_hint', 'wallet' => 'wallet_hint'][$type];

        return ['kind' => $kind, ...$base, 'target_type' => $type, 'target_id' => (int) reset($targets)];
    }
}
