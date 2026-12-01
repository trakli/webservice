<?php

namespace App\Ai\Tools\Read;

use App\Services\ImportRuleStore;
use Whilesmart\Agents\Enums\ToolPermission;
use Whilesmart\Agents\Tools\AbstractTool;
use Whilesmart\Agents\ValueObjects\ToolContext;

class ListImportRulesTool extends AbstractTool
{
    public function name(): string
    {
        return 'list_import_rules';
    }

    public function description(): string
    {
        return 'List the user\'s saved import rules: statement aliases, classification hints, '
            . 'skipped rows and import instructions, with how often each has matched.';
    }

    public function permission(): ToolPermission
    {
        return ToolPermission::READ;
    }

    /** @SuppressWarnings(PHPMD.UnusedFormalParameter) */
    public function handle(array $arguments, ToolContext $context): string|array
    {
        if ($context->user === null) {
            return ['error' => 'No authenticated user in context.'];
        }

        return ['import_rules' => array_map(fn (array $rule) => [
            ...$rule,
            'target_name' => ImportRuleStore::target($rule, $context->user)?->name,
        ], app(ImportRuleStore::class)->all($context->user))];
    }
}
