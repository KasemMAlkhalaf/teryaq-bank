<?php

namespace App\Shared\Http\Middleware;

use App\Shared\Exceptions\DomainException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * route middleware `idempotent`: money-moving requests must carry an
 * `Idempotency-Key` header (a UUID the app makes once per payment and
 * reuses on retries), so a lost response never means paying twice.
 */
class RequireIdempotencyKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $key = (string) $request->header('Idempotency-Key');
        if (! preg_match('/^[A-Za-z0-9_\-:.]{8,80}$/', $key)) {
            throw new DomainException('idempotency_key_required', 'يلزم مفتاح العملية (Idempotency-Key) بين 8 و80 حرفاً.', 400);
        }

        return $next($request);
    }
}
