<?php

namespace App\Modules\Merchants\Models;

use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** "This merchant may charge me up to X, once every N days" (ADR-13). */
class PaymentMandate extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = ['*'];

    public const STATUS_LABELS = [
        'pending' => 'بانتظار موافقتك',
        'active' => 'مفعّل',
        'revoked' => 'ملغى',
        'expired' => 'منتهي الصلاحية',
    ];

    protected function casts(): array
    {
        return [
            'max_amount_minor' => 'integer',
            'interval_days' => 'integer',
            'expires_at' => 'datetime',
            'approved_at' => 'datetime',
            'last_charged_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payer_user_id');
    }

    /** An unapproved request past its time counts as expired without a job closing it. */
    public function currentStatus(): string
    {
        return $this->status === 'pending' && $this->expires_at->isPast() ? 'expired' : $this->status;
    }

    /** The object merchants see in the API and in webhooks (never who the payer is). */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'object' => 'mandate',
            'status' => $this->currentStatus(),
            'max_amount_minor' => $this->max_amount_minor,
            'currency' => $this->currency,
            'interval_days' => $this->interval_days,
            'reference' => $this->merchant_reference,
            'description' => $this->description,
            'qr_payload' => config('bank.payments.link_scheme').'mandate/'.$this->id,
            'ended_by' => $this->ended_by,
            'expires_at' => $this->expires_at->toIso8601String(),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'last_charged_at' => $this->last_charged_at?->toIso8601String(),
            'ended_at' => $this->ended_at?->toIso8601String(),
        ];
    }
}
