<?php

namespace App\Modules\Bills\Gateway;

/**
 * How the bank talks to a biller (ADR-4: an adapter per provider, a fake one
 * for development). A real driver is written against the biller's own
 * documentation once there is a contract; nothing here assumes one.
 */
interface BillerGateway
{
    /**
     * What the account owes now.
     *
     * @throws BillerException code `bill_not_found` (unknown account) or `no_bill_due`
     */
    public function inquire(string $biller, string $account): Bill;

    /**
     * Tells the biller it has been paid. Returns the biller's receipt number.
     *
     * @throws BillerException the biller refused (the caller refunds the customer)
     * @throws BillerUnavailable the outcome is unknown (timeout): ask again later with status()
     */
    public function pay(string $biller, string $account, int $amountMinor, string $ourReference): string;

    /** For payments whose outcome was unknown: 'paid' (with receipt), 'failed', or 'unknown'. */
    public function status(string $biller, string $ourReference): array;
}
