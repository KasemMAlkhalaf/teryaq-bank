<?php

namespace App\Modules\Ledger\Models;

use App\Modules\Ledger\Enums\Side;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A debit or credit of one account within an entry. Append-only. */
class JournalLine extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'direction' => Side::class,
            'amount_minor' => 'integer',
            'balance_after_minor' => 'integer',
        ];
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'entry_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }
}
