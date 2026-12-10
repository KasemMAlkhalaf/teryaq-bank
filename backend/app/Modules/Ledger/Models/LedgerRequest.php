<?php

namespace App\Modules\Ledger\Models;

use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A posting staff asked for; it happens only when a second person approves. */
class LedgerRequest extends Model
{
    protected $guarded = ['*'];

    public const TYPE_LABELS = [
        'agent_float' => 'تمويل رصيد وكيل',
        'adjustment' => 'قيد تصحيح',
        'reversal' => 'عكس عملية',
    ];

    public const STATUS_LABELS = [
        'pending' => 'بانتظار الاعتماد',
        'approved' => 'معتمد ومنفّذ',
        'rejected' => 'مرفوض',
        'failed' => 'تعذّر التنفيذ',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'amount_minor' => 'integer',
            'reviewed_at' => 'datetime',
        ];
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'entry_id');
    }
}
