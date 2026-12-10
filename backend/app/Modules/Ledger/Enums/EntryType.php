<?php

namespace App\Modules\Ledger\Enums;

/** What business event a journal entry records. Kept in step with the DB CHECK. */
enum EntryType: string
{
    case Deposit = 'deposit';
    case Withdrawal = 'withdrawal';
    case Transfer = 'transfer';
    case Payment = 'payment';
    case Refund = 'refund';
    case Fee = 'fee';
    case Adjustment = 'adjustment';
    case Reversal = 'reversal';

    public function label(): string
    {
        return match ($this) {
            self::Deposit => 'إيداع',
            self::Withdrawal => 'سحب',
            self::Transfer => 'تحويل',
            self::Payment => 'دفع',
            self::Refund => 'استرداد',
            self::Fee => 'رسوم',
            self::Adjustment => 'تصحيح',
            self::Reversal => 'عكس عملية',
        };
    }
}
