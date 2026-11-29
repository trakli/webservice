<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class ListPartiesTool extends Tool
{
    protected string $name = 'list-parties';

    protected string $title = 'List parties';

    protected string $description = 'List the authenticated user\'s parties (people or organisations transactions are with), with their id and name.';

    public function handle(Request $request): Response
    {
        $parties = $request->user()->parties()
            ->get(['id', 'name'])
            ->map(fn ($party) => [
                'id' => $party->id,
                'name' => $party->name,
            ])
            ->all();

        return Response::json(['parties' => $parties]);
    }
}
