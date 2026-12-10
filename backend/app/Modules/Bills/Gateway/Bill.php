<?php

namespace App\Modules\Bills\Gateway;

/** A bill as the biller describes it. */
final class Bill
{
    public function __construct(
        public readonly string $biller,
        public readonly string $account,
        public readonly int $amountMinor,
        /** Masked by the biller or by us: "سمير ع." */
        public readonly ?string $customerName,
        public readonly ?string $period,
        public readonly ?string $dueDate,
    ) {}
}
