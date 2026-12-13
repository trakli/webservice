<?php

namespace App\Http\Controllers\API\v1\Admin;

use App\Events\AccountDeleted;
use App\Http\Controllers\API\ApiController;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/**
 * @OA\Tag(name="Admin", description="Admin operations")
 */
class UserController extends ApiController
{
    #[OA\Get(
        path: '/admin/users',
        summary: 'List all users',
        tags: ['Admin'],
        parameters: [
            new OA\Parameter(name: 'search', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'joined_on', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'page', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 1)),
            new OA\Parameter(name: 'per_page', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 15)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'List of users'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'joined_on' => ['nullable', 'date_format:Y-m-d'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = User::query()
            ->withSum('tokenUsages as tokens_used', 'total_tokens')
            ->withMax('tokens as last_seen_at', 'last_used_at')
            ->withMax('transactions as last_transaction_at', 'datetime')
            ->latest('created_at');
        $search = $validated['search'] ?? null;

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('username', 'like', "%{$search}%");
            });
        }

        if (isset($validated['joined_on'])) {
            $query->whereDate('created_at', $validated['joined_on']);
        }

        $users = $query->paginate($validated['per_page'] ?? 15);

        return $this->success($users);
    }

    #[OA\Get(
        path: '/admin/users/{id}',
        summary: 'Get a specific user',
        tags: ['Admin'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'User details'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'User not found'),
        ]
    )]
    public function show(int $userId): JsonResponse
    {
        $user = User::find($userId);

        if (! $user) {
            return $this->failure(__('User not found.'), 404);
        }

        $counts = [
            'transactions' => $user->transactions()->count(),
            'wallets' => $user->wallets()->count(),
            'categories' => $user->categories()->count(),
            'parties' => $user->parties()->count(),
            'groups' => $user->groups()->count(),
            'budgets' => $user->budgets()->count(),
        ];

        return $this->success([
            'user' => array_merge($user->toArray(), ['tokens_used' => $user->tokensUsed()]),
            'counts' => $counts,
            'preferences' => [
                'country' => $user->getConfigValue('country'),
                'language' => $user->getConfigValue('default-lang'),
                'currency' => $user->getConfigValue('default-currency'),
            ],
            'last_transaction_at' => optional($user->transactions()->max('datetime')),
        ]);
    }

    #[OA\Delete(
        path: '/admin/users/{id}',
        summary: 'Delete a user account',
        tags: ['Admin'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'reason', type: 'string', description: 'Reason for account deletion', maxLength: 1000),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'User deleted successfully'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'User not found'),
        ]
    )]
    public function destroy(Request $request, int $userId): JsonResponse
    {
        $user = User::find($userId);

        if (! $user) {
            return $this->failure(__('User not found.'), 404);
        }

        $email = $user->email;
        $name = sprintf('%s %s', $user->first_name, $user->last_name);
        $adminName = sprintf('%s %s', $request->user()->first_name, $request->user()->last_name);
        $reason = $request->input('reason', 'No reason provided');

        $user->tokens()->delete();
        $user->delete();

        $deletionReason = "Deleted by: {$adminName}\n\nReason: {$reason}";
        AccountDeleted::dispatch($name, $email, $deletionReason, 'Admin');

        return $this->success(null, __('User deleted successfully.'));
    }
}
