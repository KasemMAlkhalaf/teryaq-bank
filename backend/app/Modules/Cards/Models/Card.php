<?php

namespace App\Modules\Cards\Models;

use App\Modules\Identity\Models\User;
use App\Modules\Ledger\Models\LedgerAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A virtual card. Only the issuer's token and the last 4 digits live here. */
class Card extends Model
{
    protected $guarded = ['*'];

    protected $hidden = ['issuer_token'];

    public const STATUS_LABELS = ['active' => 'فعّالة', 'frozen' => 'مجمّدة', 'closed' => 'ملغاة'];

    protected function casts(): array
    {
        return ['exp_month' => 'integer', 'exp_year' => 'integer', 'daily_limit_minor' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'wallet_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(CardTransaction::class)->orderByDesc('id');
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'brand' => $this->brand,
            'last4' => $this->last4,
            'masked' => '•••• •••• •••• '.$this->last4,
            'expiry' => sprintf('%02d/%02d', $this->exp_month, $this->exp_year % 100),
            'holder_name' => $this->holder_name,
            'status' => $this->status,
            'status_label' => self::STATUS_LABELS[$this->status],
            'daily_limit_minor' => $this->daily_limit_minor,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
