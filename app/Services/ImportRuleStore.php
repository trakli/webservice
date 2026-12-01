<?php

namespace App\Services;

use App\Models\Category;
use App\Models\ImportSession;
use App\Models\Party;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Whilesmart\ModelConfiguration\Enums\ConfigValueType;
use Whilesmart\ModelConfiguration\Models\Configuration;

/**
 * Saved import rules, kept as one list in the owner's configuration.
 */
class ImportRuleStore
{
    public const KEY = 'import-rules';

    public static function targetTypeFor(string $kind): ?string
    {
        return match ($kind) {
            'party_alias' => 'party',
            'category_hint' => 'category',
            'wallet_hint' => 'wallet',
            default => null,
        };
    }

    /** @return class-string<Model> */
    public static function targetClass(string $type): string
    {
        return match ($type) {
            'party' => Party::class,
            'category' => Category::class,
            'wallet' => Wallet::class,
        };
    }

    public static function target(array $rule, Model $owner): ?Model
    {
        if (empty($rule['target_type']) || empty($rule['target_id'])) {
            return null;
        }

        return self::targetClass($rule['target_type'])::ownedBy($owner)->find($rule['target_id']);
    }

    /** @return list<array<string, mixed>> */
    public function all(User $owner): array
    {
        return array_values($owner->configurations()->where('key', self::KEY)->value('value') ?? []);
    }

    /** @return list<array<string, mixed>> */
    public function active(User $owner, bool $instructions): array
    {
        return array_values(array_filter(
            $this->all($owner),
            fn (array $rule) => ($rule['active'] ?? true) && (($rule['kind'] === 'instruction') === $instructions)
        ));
    }

    public function find(User $owner, string $ruleId): array
    {
        foreach ($this->all($owner) as $rule) {
            if ($rule['id'] === $ruleId) {
                return $rule;
            }
        }

        throw (new ModelNotFoundException())->setModel('ImportRule', [$ruleId]);
    }

    public function create(User $owner, array $data, ?int $sourceSessionId = null): array
    {
        $data = app(ImportRuleValidator::class)->validate($data, $owner);
        if ($sourceSessionId !== null) {
            ImportSession::ownedBy($owner)->findOrFail($sourceSessionId);
        }
        $now = now()->toIso8601String();
        $rule = [
            'id' => (string) Str::uuid(),
            'kind' => $data['kind'],
            'match_field' => $data['match_field'] ?? null,
            'match_mode' => $data['match_mode'] ?? null,
            'pattern' => $data['pattern'] ?? null,
            'target_type' => $data['target_type'] ?? null,
            'target_id' => $data['target_id'] ?? null,
            'instruction' => $data['instruction'] ?? null,
            'active' => $data['active'] ?? true,
            'source_session_id' => $sourceSessionId,
            'hits' => 0,
            'last_used_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $this->mutate($owner, function (array $rules) use ($rule) {
            $rules[] = $rule;

            return $rules;
        });

        return $rule;
    }

    public function update(User $owner, string $ruleId, array $changes): array
    {
        $updated = null;
        $this->mutate($owner, function (array $rules) use ($owner, $ruleId, $changes, &$updated) {
            foreach ($rules as &$rule) {
                if ($rule['id'] !== $ruleId) {
                    continue;
                }
                $fields = array_intersect_key(array_replace($rule, $changes), ImportRuleValidator::rules());
                $data = app(ImportRuleValidator::class)->validate($fields, $owner);
                $rule = [...$rule, ...array_fill_keys(array_keys(ImportRuleValidator::rules()), null), ...$data,
                    'active' => $data['active'] ?? $rule['active'], 'updated_at' => now()->toIso8601String()];
                $updated = $rule;
            }
            unset($rule);
            if ($updated === null) {
                throw (new ModelNotFoundException())->setModel('ImportRule', [$ruleId]);
            }

            return $rules;
        });

        return $updated;
    }

    public function delete(User $owner, string $ruleId): void
    {
        $this->mutate($owner, function (array $rules) use ($ruleId) {
            $kept = array_values(array_filter($rules, fn (array $rule) => $rule['id'] !== $ruleId));
            if (count($kept) === count($rules)) {
                throw (new ModelNotFoundException())->setModel('ImportRule', [$ruleId]);
            }

            return $kept;
        });
    }

    /** @param array<string, int> $hits rule id => rows matched */
    public function recordHits(User $owner, array $hits): void
    {
        if ($hits === []) {
            return;
        }
        $this->mutate($owner, function (array $rules) use ($hits) {
            foreach ($rules as &$rule) {
                if (isset($hits[$rule['id']])) {
                    $rule['hits'] = ($rule['hits'] ?? 0) + $hits[$rule['id']];
                    $rule['last_used_at'] = now()->toIso8601String();
                }
            }
            unset($rule);

            return $rules;
        });
    }

    /** @param callable(list<array<string, mixed>>): list<array<string, mixed>> $change */
    private function mutate(User $owner, callable $change): Configuration
    {
        return DB::transaction(function () use ($owner, $change) {
            $config = $owner->configurations()->where('key', self::KEY)->lockForUpdate()->first()
                ?? $owner->configurations()->create([
                    'key' => self::KEY,
                    'type' => ConfigValueType::Json->value,
                    'value' => [],
                ]);
            $config->value = array_values($change(array_values($config->value ?? [])));
            $config->save();

            return $config;
        });
    }
}
