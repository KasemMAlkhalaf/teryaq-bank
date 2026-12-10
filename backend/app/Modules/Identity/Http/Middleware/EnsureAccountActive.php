<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Shared\Exceptions\DomainException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** A suspended account's existing tokens stop working immediately. */
class EnsureAccountActive
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() && ! $request->user()->isActive()) {
            throw new DomainException('account_suspended', 'حسابك موقوف. تواصل مع الدعم.', 403);
        }

        return $next($request);
    }
}
