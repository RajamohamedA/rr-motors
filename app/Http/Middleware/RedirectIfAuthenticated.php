<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * 'guest' middleware. Logged-in users are sent to the dashboard
 * (same default as Laravel 11+: route 'dashboard' if it exists, else '/').
 */
class RedirectIfAuthenticated
{
    public function handle(Request $request, Closure $next, string ...$guards): Response
    {
        $guards = empty($guards) ? [null] : $guards;

        foreach ($guards as $guard) {
            if (Auth::guard($guard)->check()) {
                return redirect(Route::has('dashboard') ? route('dashboard') : '/');
            }
        }

        return $next($request);
    }
}
