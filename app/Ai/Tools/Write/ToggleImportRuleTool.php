<?php

namespace App\Ai\Tools\Write;

use App\Services\ImportRuleStore;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Whilesmart\Agents\ValueObjects\ParameterSpec;
use Whilesmart\Agents\ValueObjects\ToolContext;

class ToggleImportRuleTool extends AbstractWriteTool
{
    public function name(): string
    {
        return 'toggle_import_rule';
    }

    public function actionType(): string
    {
        return 'import_rule.toggle';
    }

    public function description(): string
    {
        return 'Propose enabling or disabling one of the user’s saved import rules.';
    }

    public function parameters(): array
    {
        return [ParameterSpec::string('rule_id', 'Saved import rule ID'), ParameterSpec::boolean('active', 'Whether to apply the rule on future imports')];
    }

    protected function buildPayload(array $arguments, ToolContext $context): array
    {
        $validator = Validator::make($arguments, ['rule_id' => 'required|string', 'active' => 'required|boolean']);
        $known = array_column(app(ImportRuleStore::class)->all($context->user), 'id');
        if ($validator->fails() || ! in_array($arguments['rule_id'] ?? null, $known, true)) {
            throw new InvalidArgumentException('Select one of your import rules and whether it should be active.');
        }

        return $validator->validated();
    }

    protected function summarize(array $payload, ToolContext $context): string
    {
        return ($payload['active'] ? 'Enable' : 'Disable') . ' import rule ' . $payload['rule_id'] . '.';
    }
}
