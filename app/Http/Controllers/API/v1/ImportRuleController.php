<?php

namespace App\Http\Controllers\API\v1;

use App\Http\Controllers\API\ApiController;
use App\Services\ImportRuleStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

#[OA\Tag(name: 'Import rules', description: 'Saved Trakli import instructions and mappings')]
#[OA\Schema(
    schema: 'ImportRuleInput',
    required: ['kind'],
    properties: [
        new OA\Property(
            property: 'kind',
            type: 'string',
            enum: ['party_alias', 'category_hint', 'wallet_hint', 'skip', 'instruction']
        ),
        new OA\Property(
            property: 'match_field',
            type: 'string',
            enum: ['description', 'counterparty', 'any'],
            nullable: true
        ),
        new OA\Property(
            property: 'match_mode',
            type: 'string',
            enum: ['contains', 'exact', 'starts_with'],
            nullable: true
        ),
        new OA\Property(property: 'pattern', type: 'string', maxLength: 255, nullable: true),
        new OA\Property(
            property: 'target_type',
            type: 'string',
            enum: ['party', 'category', 'wallet'],
            nullable: true
        ),
        new OA\Property(property: 'target_id', type: 'integer', nullable: true),
        new OA\Property(property: 'instruction', type: 'string', maxLength: 500, nullable: true),
        new OA\Property(property: 'active', type: 'boolean', default: true),
    ],
    type: 'object',
    description: 'Matching rules require a field, mode and pattern. '
        . 'Alias and hint rules require a target of the corresponding type owned by the caller. '
        . 'Instructions require instruction text and no matching fields. Skip and instruction rules have no target.'
)]
class ImportRuleController extends ApiController
{
    public function __construct(private ImportRuleStore $rules)
    {
    }

    #[OA\Get(
        path: '/import-rules',
        tags: ['Import rules'],
        responses: [new OA\Response(response: 200, description: 'All saved rules in the standard success envelope')]
    )]
    public function index(Request $request): JsonResponse
    {
        return $this->success($this->rules->all($request->user()));
    }

    #[OA\Post(
        path: '/import-rules',
        tags: ['Import rules'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/ImportRuleInput')
        ),
        responses: [
            new OA\Response(response: 201, description: 'Rule created'),
            new OA\Response(response: 422, description: 'Invalid rule or target'),
        ]
    )]
    public function store(Request $request): JsonResponse
    {
        return $this->success(
            $this->rules->create($request->user(), $request->all()),
            __('Import rule created.'),
            201
        );
    }

    #[OA\Get(
        path: '/import-rules/{id}',
        tags: ['Import rules'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Rule details'),
            new OA\Response(response: 404, description: 'Rule not found'),
        ]
    )]
    public function show(Request $request, string $ruleId): JsonResponse
    {
        return $this->success($this->rules->find($request->user(), $ruleId));
    }

    #[OA\Patch(
        path: '/import-rules/{id}',
        tags: ['Import rules'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/ImportRuleInput')
        ),
        responses: [
            new OA\Response(response: 200, description: 'Rule updated'),
            new OA\Response(response: 422, description: 'Invalid rule or target'),
        ]
    )]
    #[OA\Put(
        path: '/import-rules/{id}',
        tags: ['Import rules'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/ImportRuleInput')
        ),
        responses: [new OA\Response(response: 200, description: 'Rule updated')]
    )]
    public function update(Request $request, string $ruleId): JsonResponse
    {
        return $this->success(
            $this->rules->update($request->user(), $ruleId, $request->all()),
            __('Import rule updated.')
        );
    }

    #[OA\Delete(
        path: '/import-rules/{id}',
        tags: ['Import rules'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Rule deleted'),
            new OA\Response(response: 404, description: 'Rule not found'),
        ]
    )]
    public function destroy(Request $request, string $ruleId): JsonResponse
    {
        $this->rules->delete($request->user(), $ruleId);

        return $this->success(null, __('Import rule deleted.'));
    }
}
