<?php

namespace App\Modules\Ledger;

use App\Modules\Ledger\Enums\Side;
use App\Modules\Ledger\Models\LedgerAccount;

/** One line to post: debit or credit [account] by [amount] minor units. */
final class Posting
{
    public function __construct(
        public readonly LedgerAccount $account,
        public readonly Side $side,
        public readonly int $amount,
    ) {}

    public static function debit(LedgerAccount $account, int $amount): self
    {
        return new self($account, Side::Debit, $amount);
    }

    public static function credit(LedgerAccount $account, int $amount): self
    {
        return new self($account, Side::Credit, $amount);
    }
}
