<?php

namespace App\Providers;

use App\Contracts\OwnerResolver;
use App\Services\DocumentProcessorManager;
use App\Services\DocumentProcessors\CsvProcessor;
use App\Services\DocumentProcessors\RemoteDocumentProcessor;
use App\Services\IntegrationRegistry;
use App\Support\UserOwnerResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\ServiceProvider;
use App\Support\LongRunningProcesses;
use Illuminate\Concurrency\ProcessDriver;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\Queue;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Factory;
use WhileSmart\LaravelPluginEngine\Providers\PluginServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->register(PluginServiceProvider::class);
        $this->app->register(\App\Mcp\McpServiceProvider::class);

        $this->app->singleton(OwnerResolver::class, UserOwnerResolver::class);

        $this->app->bind(
            \Whilesmart\OwnerAccess\Contracts\OwnerAuthorizer::class,
            \App\Holdings\UserOwnerAuthorizer::class
        );
        $this->app->bind(
            \Whilesmart\Holdings\Contracts\HoldingPriceProvider::class,
            \App\Holdings\CoingeckoPriceProvider::class
        );

        $this->app->bind(\Whilesmart\Workspaces\Contracts\InvitationGuard::class, \App\Workspaces\InvitationGuard::class);

        $this->app->singleton(IntegrationRegistry::class);

        $this->app->singleton(DocumentProcessorManager::class, function ($app) {
            $manager = new DocumentProcessorManager();
            $manager->register($app->make(CsvProcessor::class));
            $manager->register($app->make(RemoteDocumentProcessor::class));

            return $manager;
        });

        $this->app->bind(Messaging::class, function () {
            $credentials = config('firebase.credentials') ?? env('FIREBASE_CREDENTIALS');
            if (empty($credentials) || ! file_exists(base_path($credentials))) {
                return null;
            }

            $factory = (new Factory())
                ->withServiceAccount(base_path($credentials));

            return $factory->createMessaging();
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Carbon::serializeUsing(fn ($carbon) => $carbon->format('Y-m-d\TH:i:s\Z'));

        // Concurrent tasks here wait on model calls, which outlast the default 60 second process limit.
        Concurrency::extend('process', fn () => new ProcessDriver(new LongRunningProcesses()));

        // Jobs set the locale of the person they serve; a worker runs many jobs, so each starts from the default.
        Queue::looping(fn () => app()->setLocale(config('app.locale')));
    }
}
