<?php

namespace App\Providers;

use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * Where users go after login when no other redirect applies.
     */
    public const HOME = '/dashboard';

    public function boot(): void
    {
        $this->routes(function () {
            // Health check (was `health: '/up'` in the Laravel 11+ bootstrap).
            Route::get('/up', fn () => response('OK', 200))->name('health');

            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
        });
    }
}
