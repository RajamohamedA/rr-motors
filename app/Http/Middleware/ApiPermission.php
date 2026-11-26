<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Permission check for token-authenticated API routes.
 *
 * Usage: ->middleware('api.can:sales.view') or 'api.can:sales.create|sales.edit'
 * (any one of the listed permissions is enough). Uses the same Spatie
 * permissions and roles as the web app.
 */
class ApiPermission
{
    public function handle(Request $request, Closure $next, string $permissions): Response
    {
        $user = $request->user();

        abort_unless($user, 401, 'Unauthenticated.');

        $allowed = collect(explode('|', $permissions))
            ->map(fn(string $p) => trim($p))
            ->filter()
            ->contains(fn(string $p) => $user->can($p));

        abort_unless(
            $allowed,
            403,
            'You do not have permission for this action.'
        );

        return $next($request);
    }
}
