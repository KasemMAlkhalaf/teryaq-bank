<?php

use App\Modules\Agents\CashOutService;
use App\Modules\Bills\BillPaymentService;
use App\Modules\Ledger\Services\LedgerVerifier;
use App\Modules\Merchants\Services\PaymentService;
use App\Modules\Merchants\Services\Webhooks;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// Re-derives every balance from the journal and checks the trial balance.
// Exit code 1 when anything is off, so monitoring can alert on it.
Artisan::command('ledger:verify', function (LedgerVerifier $verifier) {
    $report = $verifier->run();
    $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    if ($report['ok']) {
        $this->info("Ledger OK: {$report['accounts']} accounts, {$report['entries']} entries.");

        return 0;
    }
    $this->error('Ledger check FAILED. Investigate before any further posting.');

    return 1;
})->purpose('Check that the ledger balances and every stored balance matches its lines');

Schedule::command('ledger:verify')->dailyAt('02:30');

// Cash-out codes nobody used: the held money goes back to the wallet.
Artisan::command('cashouts:expire', function (CashOutService $cashOuts) {
    $this->info('Released: '.$cashOuts->expireOverdue());
})->purpose('Return the money of expired cash-out codes to the wallets');

Schedule::command('cashouts:expire')->everyMinute()->withoutOverlapping();

// Payment requests nobody paid in time (and their webhooks).
Artisan::command('payments:expire', function (PaymentService $payments) {
    $this->info('Expired: '.$payments->expireOverdue());
})->purpose('Close payment requests past their time');

// Webhooks that failed before: retried with backoff.
Artisan::command('webhooks:deliver', function (Webhooks $webhooks) {
    $this->info('Attempted: '.$webhooks->deliverDue());
})->purpose('Send due merchant webhooks');

Schedule::command('payments:expire')->everyMinute()->withoutOverlapping();
Schedule::command('webhooks:deliver')->everyMinute()->withoutOverlapping();

// Bill payments whose biller didn't answer: ask again (never refund on a guess).
Artisan::command('bills:reconcile', function (BillPaymentService $bills) {
    $r = $bills->reconcile();
    $this->info("Paid: {$r['paid']}, refunded: {$r['refunded']}, still unknown: {$r['unknown']}");
})->purpose('Settle bill payments whose outcome at the biller was unknown');

Schedule::command('bills:reconcile')->everyFiveMinutes()->withoutOverlapping();
