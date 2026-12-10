<?php

namespace App\Modules\Wallets;

/** Fee for an operation (config bank.fees), in minor units. */
final class Fees
{
    public static function for(string $operation, int $amount): int
    {
        $rule = config("bank.fees.$operation");
        if ($rule === null) {
            throw new \InvalidArgumentException("No fee rule for [$operation].");
        }
        if ((int) $rule['bp'] === 0) {
            return 0;
        }
        $fee = intdiv($amount * (int) $rule['bp'] + 5_000, 10_000); // rounded half up

        return max((int) $rule['min_minor'], min((int) $rule['max_minor'], $fee));
    }
}
