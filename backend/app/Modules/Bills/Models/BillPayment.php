<?php

namespace App\Modules\Bills\Models;

use App\Modules\Identity\Models\User;
use App\Modules\Ledger\Models\JournalEntry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BillPayment extends Model
{
    protected $guarded = ['*'];

    public const STATUS_LABELS = [
        'processing' => 'قيد التنفيذ لدى الجهة',
        'paid' => 'مدفوعة',
        'refunded' => 'لم تتم وأعيد المبلغ',
    ];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'fee_minor' => 'integer', 'completed_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'entry_id');
    }

    public function billerName(): string
    {
        return (string) config("bank.billers.{$this->biller}.name_ar", $this->biller);
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'biller' => $this->biller,
            'biller_name' => $this->billerName(),
            'account' => $this->account,
            'customer_name' => $this->customer_name,
            'amount_minor' => $this->amount_minor,
            'fee_minor' => $this->fee_minor,
            'status' => $this->status,
            'status_label' => self::STATUS_LABELS[$this->status],
            'biller_reference' => $this->biller_reference,
            'failure_reason' => $this->failure_reason,
            'created_at' => $this->created_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
        ];
    }
}
