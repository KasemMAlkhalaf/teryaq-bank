<?php

namespace App\Modules\Agents\Models;

use App\Modules\Identity\Models\User;
use App\Modules\Ledger\Models\JournalEntry;
use App\Modules\Ledger\Models\LedgerAccount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A customer's cash withdrawal: money held until an agent pays it out. */
class CashOutRequest extends Model
{
    protected $guarded = ['*'];

    protected $hidden = ['code'];

    public const STATUS_LABELS = [
        'pending' => 'بانتظار الاستلام من وكيل',
        'completed' => 'تم الاستلام',
        'cancelled' => 'ملغى',
        'expired' => 'انتهت صلاحيته',
    ];

    protected function casts(): array
    {
        return [
            'code' => 'encrypted',
            'amount_minor' => 'integer',
            'fee_minor' => 'integer',
            'attempts' => 'integer',
            'expires_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'wallet_id');
    }

    public function holdEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'hold_entry_id');
    }

    public function settleEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'settle_entry_id');
    }

    public function agentAccount(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'agent_account_id');
    }

    /** @param Builder<CashOutRequest> $query */
    public function scopeOpen(Builder $query): void
    {
        $query->where('status', 'pending')->where('expires_at', '>', now());
    }
}
