<?php

namespace App\Modules\Cards\Models;

use App\Modules\Ledger\Models\JournalEntry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One authorization the issuer asked about, and our answer. */
class CardTransaction extends Model
{
    protected $guarded = ['*'];

    public const DECLINES = [
        'card_inactive' => 'البطاقة مجمّدة أو ملغاة',
        'insufficient_funds' => 'الرصيد غير كافٍ',
        'card_daily_limit' => 'تجاوز حد البطاقة اليومي',
        'limit_daily' => 'تجاوز الحد اليومي للحساب',
        'limit_monthly' => 'تجاوز الحد الشهري للحساب',
        'security_hold' => 'الحساب في فترة حماية بعد إعادة التعيين',
        'account_frozen' => 'المحفظة مجمّدة',
        'currency_not_supported' => 'عملة غير مدعومة',
    ];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer'];
    }

    public function card(): BelongsTo
    {
        return $this->belongsTo(Card::class);
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'entry_id');
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'amount_minor' => $this->amount_minor,
            'merchant_name' => $this->merchant_name,
            'status' => $this->status,
            'status_label' => ['approved' => 'مقبولة', 'declined' => 'مرفوضة', 'reversed' => 'أُلغيت وأعيد المبلغ'][$this->status],
            'decline_reason' => $this->decline_code ? (self::DECLINES[$this->decline_code] ?? $this->decline_code) : null,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
