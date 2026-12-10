<?php

namespace App\Modules\Ledger\Enums;

/** Frozen and closed accounts take no postings at all. */
enum AccountStatus: string
{
    case Active = 'active';
    case Frozen = 'frozen';
    case Closed = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'فعّال',
            self::Frozen => 'مجمّد',
            self::Closed => 'مغلق',
        };
    }
}
