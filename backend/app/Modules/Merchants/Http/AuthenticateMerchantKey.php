<?php

namespace App\Modules\Merchants\Http;

use App\Modules\Merchants\Models\MerchantApiKey;
use App\Shared\Exceptions\DomainException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * route middleware `merchant.key`: `Authorization: Bearer {key_id}.{secret}`.
 * Puts the key and its merchant on the request (attributes `merchant_key`,
 * `merchant`). Unknown, wrong and revoked keys all get the same 401.
 */
class AuthenticateMerchantKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) $request->bearerToken();
        [$keyId, $secret] = array_pad(explode('.', $token, 2), 2, '');

        $key = $keyId !== '' ? MerchantApiKey::where('key_id', $keyId)->with('merchant')->first() : null;
        $valid = $key !== null && $key->isUsable() && hash_equals($key->secret_hash, MerchantApiKey::hashSecret($secret));
        if (! $valid) {
            throw new DomainException('invalid_api_key', 'مفتاح الربط غير صالح.', 401);
        }
        if (! $key->merchant->isActive()) {
            throw new DomainException('merchant_inactive', 'حساب التاجر غير فعّال.', 403);
        }
        if ($key->last_used_at === null || $key->last_used_at->lt(now()->subMinute())) {
            $key->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        $request->attributes->set('merchant_key', $key);
        $request->attributes->set('merchant', $key->merchant);

        return $next($request);
    }
}
