<?php

namespace App\Modules\Merchants\Models;

use App\Modules\Identity\Models\User;
use App\Modules\Ledger\Models\JournalEntry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** "Pay this merchant this amount": paid at most once, by one customer. */
class PaymentIntent extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = ['*'];

    public const STATUS_LABELS = [
        'requires_payment' => 'بانتظار الدفع',
        'succeeded' => 'مدفوع',
        'cancelled' => 'ملغى',
        'expired' => 'منتهي الصلاحية',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'fee_minor' => 'integer',
            'refunded_minor' => 'integer',
            'metadata' => 'array',
            'expires_at' => 'datetime',
            'paid_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public static function newId(string $prefix = 'pi_'): string
    {
        return $prefix.Str::lower(Str::random(24));
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payer_user_id');
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'entry_id');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(PaymentRefund::class, 'intent_id')->orderBy('created_at');
    }

    public function isPayable(): bool
    {
        return $this->status === 'requires_payment' && $this->expires_at->isFuture();
    }

    public function qrPayload(): string
    {
        return config('bank.payments.link_scheme').'pay/'.$this->id;
    }

    /** The object merchants see in the API and in webhooks. */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'object' => 'payment',
            'status' => $this->status,
            'amount_minor' => $this->amount_minor,
            'currency' => $this->currency,
            'fee_minor' => $this->fee_minor,
            'net_minor' => $this->status === 'succeeded' ? $this->amount_minor - $this->fee_minor : null,
            'refunded_minor' => $this->refunded_minor,
            'reference' => $this->merchant_reference,
            'description' => $this->description,
            'source' => $this->source,
            'mandate' => $this->mandate_id,
            'qr_payload' => $this->qrPayload(),
            'ledger_reference' => $this->entry?->reference,
            'metadata' => $this->metadata,
            'expires_at' => $this->expires_at->toIso8601String(),
            'paid_at' => $this->paid_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'refunds' => $this->relationLoaded('refunds') ? $this->refunds->map->toApi()->values()->all() : null,
        ];
    }
}
