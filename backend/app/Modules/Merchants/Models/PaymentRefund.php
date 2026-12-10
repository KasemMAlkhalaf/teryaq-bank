<?php

namespace App\Modules\Merchants\Models;

use App\Modules\Ledger\Models\JournalEntry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentRefund extends Model
{
    public $incrementing = false;

    public const UPDATED_AT = null;

    protected $keyType = 'string';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'fee_returned_minor' => 'integer', 'created_at' => 'datetime'];
    }

    public function intent(): BelongsTo
    {
        return $this->belongsTo(PaymentIntent::class, 'intent_id');
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'entry_id');
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'object' => 'refund',
            'payment' => $this->intent_id,
            'amount_minor' => $this->amount_minor,
            'reason' => $this->reason,
            'ledger_reference' => $this->entry?->reference,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
