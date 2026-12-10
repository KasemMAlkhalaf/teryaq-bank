<?php

namespace App\Modules\Merchants\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Server credentials of a merchant: `{key_id}.{secret}` in the
 * Authorization header. Only an HMAC of the secret is stored; the secret
 * and the webhook signing secret are shown once, when the key is made.
 */
class MerchantApiKey extends Model
{
    protected $guarded = ['*'];

    protected $hidden = ['secret_hash', 'webhook_secret'];

    protected function casts(): array
    {
        return [
            'webhook_secret' => 'encrypted',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    public function isUsable(): bool
    {
        return $this->revoked_at === null;
    }

    public static function hashSecret(string $secret): string
    {
        return hash_hmac('sha256', $secret, (string) config('app.key'));
    }
}
