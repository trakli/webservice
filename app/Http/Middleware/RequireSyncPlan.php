<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Whilesmart\Entitlements\Contracts\Entitlements;
use Whilesmart\Entitlements\Contracts\OwnerResolver;

class RequireSyncPlan
{
    public const FEATURE = 'sync';

    public const CLIENT_HEADER = 'X-Trakli-Client';

    private const OPEN = [
        'api/v1/user',
        'api/v1/account',
        'api/v1/feedback',
        'api/v1/exchange-rates',
        'api/v1/asset-prices',
        'api/v1/asset-prices/*',
    ];

    public function __construct(private Entitlements $entitlements, private OwnerResolver $owners)
    {
    }

    public function handle(Request $request, Closure $next)
    {
        if (! $this->fromApp($request) || $request->is(...self::OPEN)) {
            return $next($request);
        }

        $result = $this->entitlements->check($this->owners->resolve($request), self::FEATURE);

        if (! $result->allowed) {
            return app(config('user-authentication.response_formatter'))->failure(
                'Syncing this device requires a paid plan.',
                402,
                ['feature' => self::FEATURE, 'reason' => $result->reason],
            );
        }

        return $next($request);
    }

    // Installed app versions send no client header; dart:io names itself in the user agent.
    private function fromApp(Request $request): bool
    {
        return $request->header(self::CLIENT_HEADER) === 'mobile'
            || Str::startsWith((string) $request->userAgent(), 'Dart/');
    }
}
