<?php

namespace App\Modules\Identity\Models;

use App\Modules\Identity\Enums\CodePurpose;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** A one-time SMS code. Only its HMAC is stored. */
class VerificationCode extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['phone', 'purpose', 'code_hash', 'expires_at', 'ip_address'];

    protected $hidden = ['code_hash'];

    protected function casts(): array
    {
        return [
            'purpose' => CodePurpose::class,
            'attempts' => 'integer',
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
        ];
    }

    /** @param Builder<VerificationCode> $query */
    public function scopeUsable(Builder $query): void
    {
        $query->whereNull('consumed_at')->where('expires_at', '>', now());
    }
}
