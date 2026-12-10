<?php

namespace App\Modules\Merchants\Models;

use App\Modules\Identity\Models\User;
use App\Modules\Ledger\Models\LedgerAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A business that accepts Teryaq Bank payments. */
class Merchant extends Model
{
    protected $guarded = ['*'];

    public const STATUS_LABELS = ['pending' => 'قيد المراجعة', 'active' => 'فعّال', 'suspended' => 'موقوف', 'rejected' => 'مرفوض'];

    protected function casts(): array
    {
        return ['fee_bp' => 'integer', 'reviewed_at' => 'datetime'];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'wallet_id');
    }

    public function apiKeys(): HasMany
    {
        return $this->hasMany(MerchantApiKey::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /** What the shop's printed QR code carries. */
    public function qrPayload(): string
    {
        return config('bank.payments.link_scheme').'m/'.$this->code;
    }
}
