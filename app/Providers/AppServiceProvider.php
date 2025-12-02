<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use App\Services\HoldService;
use App\Services\MetricsService;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(HoldService::class, function ($app) {
            return new HoldService(env('HOLDS_TTL', 120));
        });
        $this->app->singleton(MetricsService::class, function ($app) {
            return new MetricsService();
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
