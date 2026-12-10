<?php

namespace App\Modules\Identity\Http\Middleware;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** route middleware `permission:ledger.view` — every listed permission is required. */
class RequirePermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = $request->user();
        foreach ($permissions as $permission) {
            if (! $user || ! $user->hasPermission($permission)) {
                throw new AuthorizationException;
            }
        }

        return $next($request);
    }
}
