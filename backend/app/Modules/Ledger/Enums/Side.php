<?php

namespace App\Modules\Ledger\Enums;

/** Debit or credit: the side of a journal line, and an account's normal side. */
enum Side: string
{
    case Debit = 'debit';
    case Credit = 'credit';

    public function opposite(): self
    {
        return $this === self::Debit ? self::Credit : self::Debit;
    }
}
