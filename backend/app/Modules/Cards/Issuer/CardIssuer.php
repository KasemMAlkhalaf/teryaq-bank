<?php

namespace App\Modules\Cards\Issuer;

/**
 * The licensed card issuer partner (ADR-12). It holds the card numbers, CVV
 * and the card network membership; the bank holds the money. The bank only
 * ever receives a token and the last four digits, and answers the issuer's
 * authorization requests (see CardService::authorize).
 */
interface CardIssuer
{
    public function issueVirtual(string $holderName, string $ourCustomerRef): IssuedCard;

    /** active | frozen | closed, mirrored at the issuer. */
    public function setStatus(string $token, string $status): void;
}
