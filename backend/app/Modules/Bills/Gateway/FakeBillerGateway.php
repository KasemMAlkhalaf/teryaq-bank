<?php

namespace App\Modules\Bills\Gateway;

use Illuminate\Support\Facades\Cache;

/**
 * Development driver: behaves like a biller so the whole flow can be tried
 * without a contract. Deterministic by the account number's last digit:
 *
 *   …0  no bill due              …8  the biller doesn't answer (outcome unknown,
 *   …1  unknown account                 settled later as paid by status())
 *   …9  the biller refuses the payment (the customer is refunded)
 *   other: a bill of 10,000–99,000 SYP derived from the number.
 */
class FakeBillerGateway implements BillerGateway
{
    public function inquire(string $biller, string $account): Bill
    {
        $last = substr($account, -1);
        if ($last === '1') {
            throw new BillerException('bill_not_found', 'لا يوجد اشتراك بهذا الرقم لدى الجهة.');
        }
        if ($last === '0') {
            throw new BillerException('no_bill_due', 'لا توجد فاتورة مستحقة على هذا الاشتراك.');
        }
        $pounds = 10_000 + (crc32($biller.$account) % 90) * 1_000;

        return new Bill($biller, $account, $pounds * 100, 'مشترك تجريبي', now()->subMonth()->format('Y-m'), now()->addDays(10)->toDateString());
    }

    public function pay(string $biller, string $account, int $amountMinor, string $ourReference): string
    {
        $last = substr($account, -1);
        if ($last === '9') {
            throw new BillerException('biller_refused', 'رفضت الجهة الدفعة (تجريبي).');
        }
        if ($last === '8') {
            Cache::put("fake-biller:$ourReference", 'paid', 3600);
            throw new BillerUnavailable('The demo biller did not answer.');
        }

        return 'DEMO-'.strtoupper(substr(sha1($ourReference), 0, 10));
    }

    public function status(string $biller, string $ourReference): array
    {
        return Cache::get("fake-biller:$ourReference") === 'paid'
            ? ['status' => 'paid', 'receipt' => 'DEMO-'.strtoupper(substr(sha1($ourReference), 0, 10))]
            : ['status' => 'unknown'];
    }
}
