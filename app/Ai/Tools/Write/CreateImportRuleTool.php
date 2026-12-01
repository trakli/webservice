<?php

namespace App\Ai\Tools\Write;

use App\Services\ImportRuleValidator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Whilesmart\Agents\ValueObjects\ParameterSpec;
use Whilesmart\Agents\ValueObjects\ToolContext;

class CreateImportRuleTool extends AbstractWriteTool
{
    public function name(): string
    {
        return 'create_import_rule';
    }

    public function actionType(): string
    {
        return 'import_rule.create';
    }

    public function description(): string
    {
        return 'Propose saving an import rule that future imports apply automatically.';
    }

    public function parameters(): array
    {
        return [
            ParameterSpec::enum('kind', 'Rule kind', ['party_alias', 'category_hint', 'wallet_hint', 'skip', 'instruction']),
            ParameterSpec::enum('match_field', 'Statement text field', ['description', 'counterparty', 'any'], false),
            ParameterSpec::enum('match_mode', 'Matching mode', ['contains', 'exact', 'starts_with'], false),
            ParameterSpec::string('pattern', 'Text to match', false),
            ParameterSpec::enum('target_type', 'Target resource', ['party', 'category', 'wallet'], false),
            ParameterSpec::number('target_id', 'Existing target id', false),
            ParameterSpec::string('instruction', 'Classification instruction', false),
        ];
    }

    protected function buildPayload(array $arguments, ToolContext $context): array
    {
        $payload = array_filter(
            array_intersect_key($arguments, ImportRuleValidator::rules()),
            fn ($value) => $value !== null && $value !== ''
        );
        try {
            return app(ImportRuleValidator::class)->validate($payload, $context->user);
        } catch (ValidationException $exception) {
            throw new InvalidArgumentException(implode(' ', $exception->validator->errors()->all()));
        }
    }

    protected function summarize(array $payload, ToolContext $context): string
    {
        return $payload['kind'] === 'instruction'
            ? 'Save the import instruction "' . $payload['instruction'] . '".'
            : 'Save an import rule for "' . $payload['pattern'] . '".';
    }
}
