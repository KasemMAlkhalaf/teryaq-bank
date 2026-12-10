<?php

namespace App\Modules\Aml\Models;

use App\Modules\Identity\Models\User;
use App\Modules\Ledger\Models\JournalEntry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AmlAlert extends Model
{
    protected $guarded = ['*'];

    public const RULE_LABELS = [
        'large_transaction' => 'عملية كبيرة',
        'structuring' => 'تجزئة مبالغ قرب حد الإبلاغ',
        'velocity' => 'عمليات كثيرة خلال وقت قصير',
        'new_account' => 'مبلغ كبير لحساب جديد',
    ];

    public const STATUS_LABELS = ['open' => 'مفتوح', 'cleared' => 'لا شبهة', 'escalated' => 'مُحال للتحقيق'];

    protected function casts(): array
    {
        return [
            'details' => 'array',
            'reviewed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'entry_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
