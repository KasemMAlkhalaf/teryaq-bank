<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Shared\Exceptions\DomainException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** route middleware `phone.verified`: for actions that need a confirmed number (selling). */
class EnsurePhoneVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() && $request->user()->phone_verified_at === null) {
            throw new DomainException('phone_not_verified', 'أكّد رقم موبايلك أولاً.', 403);
        }

        return $next($request);
    }
}
