<?php

namespace App\Modules\Cards\Issuer;

/** What the issuer tells us about a new card: never the full number or CVV. */
final class IssuedCard
{
    public function __construct(
        public readonly string $token,
        public readonly string $brand,
        public readonly string $last4,
        public readonly int $expMonth,
        public readonly int $expYear,
    ) {}
}
