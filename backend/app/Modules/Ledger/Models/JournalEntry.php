<?php

namespace App\Modules\Ledger\Models;

use App\Modules\Identity\Models\User;
use App\Modules\Ledger\Enums\EntryType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** One business event in the ledger. Append-only (database trigger). */
class JournalEntry extends Model
{
    public $timestamps = false;

    protected $guarded = ['*'];

    protected $hidden = ['request_hash'];

    protected function casts(): array
    {
        return [
            'type' => EntryType::class,
            'metadata' => 'array',
            'posted_at' => 'datetime',
        ];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class, 'entry_id')->orderBy('id');
    }

    public function reverses(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_entry_id');
    }

    public function reversedBy(): HasOne
    {
        return $this->hasOne(self::class, 'reverses_entry_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
