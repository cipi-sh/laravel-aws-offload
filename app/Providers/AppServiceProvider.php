<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Counted in the default cache store (Valkey), which the server and
        // every Lambda instance share: one budget per visitor.
        RateLimiter::for('mail', fn (Request $request) => Limit::perMinute(3)->by($request->ip()));
        RateLimiter::for('pdf', fn (Request $request) => Limit::perMinute(30)->by($request->ip()));
        RateLimiter::for('heavy', fn (Request $request) => Limit::perMinute(3)->by($request->ip()));
    }
}
