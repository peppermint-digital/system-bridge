<?php

namespace Peppermint\SystemBridge;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Peppermint\SystemBridge\Http\Middleware\PrueftVerbindung;
use Peppermint\SystemBridge\Konsole\PruefenCommand;

class SystemBridgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/system-bridge.php', 'system-bridge');
        $this->app->singleton(Adresse::class);
        $this->app->singleton(Verzeichnis::class);
    }

    public function boot(): void
    {
        $this->publishes([__DIR__.'/../config/system-bridge.php' => config_path('system-bridge.php')], 'system-bridge-config');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        Route::aliasMiddleware('verbindung', PrueftVerbindung::class);
        RateLimiter::for('verbindungen', fn (Request $request) => Limit::perMinute(60)->by((string) $request->ip()));

        if ($this->app->runningInConsole()) {
            $this->commands([PruefenCommand::class]);
        }

        // Erst wenn alle Provider fertig sind: Ohne Gate im Produkt gibt es
        // keine einzige Route.
        $this->app->booted(function (): void {
            if ($this->app->routesAreCached() || ! Gate::has(Zugang::RECHT)) {
                return;
            }

            require __DIR__.'/../routes/web.php';
            require __DIR__.'/../routes/api.php';

            Route::getRoutes()->refreshNameLookups();
            Route::getRoutes()->refreshActionLookups();
        });
    }
}
