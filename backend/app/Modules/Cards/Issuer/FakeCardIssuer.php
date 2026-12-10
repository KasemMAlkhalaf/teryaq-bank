<?php

namespace App\Modules\Cards\Issuer;

use Illuminate\Support\Str;

/**
 * Development driver: issues pretend virtual cards (brand "DEMO") so the app,
 * the dashboard and the authorization flow can be tried. A real issuer is a
 * new driver written against that partner's API once there is a contract.
 */
class FakeCardIssuer implements CardIssuer
{
    public function issueVirtual(string $holderName, string $ourCustomerRef): IssuedCard
    {
        return new IssuedCard(
            'demo_card_'.Str::lower(Str::random(20)),
            'DEMO',
            str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT),
            (int) now()->format('n'),
            (int) now()->addYears(3)->format('Y'),
        );
    }

    public function setStatus(string $token, string $status): void
    {
        // Nothing to tell: the demo issuer asks us for every authorization anyway.
    }
}
