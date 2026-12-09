<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Mcp\Auth\McpGateRegistrar;
use App\Mcp\Plugins\McpPluginManager;
use App\Mcp\Server\TrakliMcpServer;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Laravel\Mcp\Facades\Mcp;

class McpServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../../config/mcp.php', 'mcp');

        $this->app->singleton(McpPluginManager::class, fn () => new McpPluginManager());
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([Console\McpPluginsCommand::class]);

            $this->publishes([
                __DIR__ . '/../../config/mcp.php' => config_path('mcp.php'),
            ], 'mcp-config');
        }

        McpGateRegistrar::register();
        $this->grantDefaultWriteGates();

        if (! config('mcp.enabled', false)) {
            return;
        }

        $this->registerRoutes();
    }

    /**
     * A user acts on their own data through their own token, so the write gates
     * default to allowed. An operator can define these gates elsewhere to scope
     * or lock down MCP writes without touching this code.
     */
    protected function grantDefaultWriteGates(): void
    {
        foreach (['transactions.manage', 'wallets.manage'] as $gate) {
            if (! Gate::has($gate)) {
                Gate::define($gate, fn () => true);
            }
        }
    }

    /**
     * Register the MCP endpoint on the package's own Streamable-HTTP transport.
     * Clients authenticate with a Sanctum bearer token or, when the
     * authorization code grant is on, an OAuth access token a user approved.
     */
    protected function registerRoutes(): void
    {
        $guards = config('mcp.auth.guard', 'sanctum');

        if (config('client-credentials.authorization_code.enabled')) {
            $guards .= ',' . config('client-credentials.authorization_code.guard', 'oauth');
        }

        $middleware = ['auth:' . $guards];

        if (config('mcp.rate_limit.enabled', true)) {
            $middleware[] = 'throttle:'
                . config('mcp.rate_limit.max_requests', 60)
                . ',' . config('mcp.rate_limit.decay_minutes', 1);
        }

        Mcp::web(config('mcp.endpoint', 'mcp'), TrakliMcpServer::class)
            ->middleware($middleware);
    }
}
