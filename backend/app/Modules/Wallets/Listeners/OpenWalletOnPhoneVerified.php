<?php

namespace App\Modules\Wallets\Listeners;

use App\Modules\Identity\Events\PhoneVerified;
use App\Modules\Ledger\Services\LedgerAccounts;

/** A confirmed number (KYC level 1) gets a basic wallet straight away. */
class OpenWalletOnPhoneVerified
{
    public function __construct(private readonly LedgerAccounts $accounts) {}

    public function handle(PhoneVerified $event): void
    {
        if ($event->user->hasRole('customer')) {
            $this->accounts->openWallet($event->user);
        }
    }
}
