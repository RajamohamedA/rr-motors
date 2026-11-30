<?php

namespace App\Support;

use Closure;

/**
 * Laravel 10 stand-in for Laravel 11's Illuminate\Routing\Controllers\Middleware.
 *
 * Controllers declare their middleware with
 *     public static function routeMiddleware(): array
 *     {
 *         return [ new Middleware('permission:sales.view', only: ['index']) ];
 *     }
 * and App\Http\Controllers\Controller::getMiddleware() applies them.
 */
final class ControllerMiddleware
{
    /**
     * @param Closure|string|array<int, Closure|string> $middleware
     * @param array<int, string>|null $only
     * @param array<int, string>|null $except
     */
    public function __construct(
        public Closure|string|array $middleware,
        public ?array $only = null,
        public ?array $except = null,
    ) {
    }
}
