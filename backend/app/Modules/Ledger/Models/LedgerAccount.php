<?php

namespace App\Modules\Ledger\Models;

use App\Modules\Identity\Models\User;
use App\Modules\Ledger\Enums\AccountStatus;
use App\Modules\Ledger\Enums\AccountType;
use App\Modules\Ledger\Enums\Side;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A wallet or one of the bank's own accounts. Nothing here is mass
 * assignable: accounts are opened by AccountService and their balance only
 * moves through LedgerService::post().
 */
class LedgerAccount extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'type' => AccountType::class,
            'normal_side' => Side::class,
            'status' => AccountStatus::class,
            'allow_negative' => 'boolean',
            'balance_minor' => 'integer',
            'frozen_at' => 'datetime',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class, 'account_id');
    }

    public function isActive(): bool
    {
        return $this->status === AccountStatus::Active;
    }

    /** How a line on [side] moves this account's balance: +amount or -amount. */
    public function delta(Side $side, int $amount): int
    {
        return $side === $this->normal_side ? $amount : -$amount;
    }

    /** "700000000012" -> "7000 0000 0012"; bank accounts stay as they are. */
    public function formattedNumber(): string
    {
        return ctype_digit($this->number) ? trim(chunk_split($this->number, 4, ' ')) : $this->number;
    }
}
