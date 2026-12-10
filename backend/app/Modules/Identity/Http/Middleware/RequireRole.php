<?php

namespace App\Modules\Identity\Http\Middleware;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** route middleware `role:admin,support` — any one of the roles is enough. */
class RequireRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();
        if (! $user || ! ($user->hasRole('super_admin') || $user->hasRole(...$roles))) {
            throw new AuthorizationException;
        }

        return $next($request);
    }
}
