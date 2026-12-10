<?php

namespace Tests\Feature\Bills;

use App\Modules\Bills\Models\BillPayment;
use App\Modules\Identity\Enums\RoleName;
use App\Modules\Ledger\Services\LedgerVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The fake biller: account …0 nothing due, …1 unknown, …8 no answer, …9 refuses. */
class BillPaymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_inquiry_then_payment_with_pin_moves_the_money_to_the_billers_account(): void
    {
        $user = $this->withPin($this->customerWithWallet(50_000_000));
        $h = $this->asUser($user);

        $this->getJson('/api/v1/bills/billers', $h)->assertOk()->assertJsonPath('data.0.code', 'demo-electricity');
        $this->postJson('/api/v1/bills/inquiry', ['biller' => 'demo-electricity', 'account' => '12345670'], $h)
            ->assertStatus(422)->assertJsonPath('error.code', 'no_bill_due');
        $this->postJson('/api/v1/bills/inquiry', ['biller' => 'demo-electricity', 'account' => '12345671'], $h)
            ->assertStatus(422)->assertJsonPath('error.code', 'bill_not_found');
        $this->postJson('/api/v1/bills/inquiry', ['biller' => 'demo-electricity', 'account' => 'abc'], $h)
            ->assertStatus(422)->assertJsonPath('error.code', 'account_invalid');

        $bill = $this->postJson('/api/v1/bills/inquiry', ['biller' => 'demo-electricity', 'account' => '١٢٣٤٥٦٧٢'], $h)
            ->assertOk()->assertJsonPath('data.account', '12345672')->json('data');

        $body = ['biller' => 'demo-electricity', 'account' => '12345672', 'amount_minor' => $bill['amount_minor'], 'pin' => '246810'];
        $this->postJson('/api/v1/bills/pay', [...$body, 'amount_minor' => $bill['amount_minor'] - 100], $this->moneyHeaders($user))
            ->assertStatus(409)->assertJsonPath('error.code', 'amount_mismatch');
        $paid = $this->postJson('/api/v1/bills/pay', $body, $this->moneyHeaders($user, 'bill-key-0001'))
            ->assertCreated()->assertJsonPath('data.status', 'paid')->json('data');
        $this->postJson('/api/v1/bills/pay', $body, $this->moneyHeaders($user, 'bill-key-0001'))
            ->assertCreated()->assertJsonPath('data.id', $paid['id']); // retry: once

        $this->assertStringStartsWith('DEMO-', $paid['biller_reference']);
        $this->assertSame(50_000_000 - $bill['amount_minor'], $user->wallet->fresh()->balance_minor);
        $this->assertSame($bill['amount_minor'], $this->system('SYS-BILLERS-PAYABLE')->balance_minor);
        $this->getJson('/api/v1/wallet/transactions', $h)
            ->assertJsonPath('data.0.type', 'payment')
            ->assertJsonPath('data.0.counterparty.name', 'الكهرباء (تجريبي)');
        $this->getJson('/api/v1/bills/payments', $h)->assertJsonPath('data.0.biller_name', 'الكهرباء (تجريبي)');
    }

    public function test_a_refused_payment_is_refunded_at_once(): void
    {
        $user = $this->withPin($this->customerWithWallet(50_000_000));
        $amount = $this->postJson('/api/v1/bills/inquiry', ['biller' => 'demo-water', 'account' => '7777779'], $this->asUser($user))->json('data.amount_minor');

        $this->postJson('/api/v1/bills/pay', ['biller' => 'demo-water', 'account' => '7777779', 'amount_minor' => $amount, 'pin' => '246810'], $this->moneyHeaders($user))
            ->assertCreated()
            ->assertJsonPath('data.status', 'refunded')
            ->assertJsonPath('data.failure_reason', 'رفضت الجهة الدفعة (تجريبي).');

        $this->assertSame(50_000_000, $user->wallet->fresh()->balance_minor);
        $this->assertSame(0, $this->system('SYS-BILLERS-PAYABLE')->balance_minor);
        $this->assertTrue(app(LedgerVerifier::class)->run()['ok']);
    }

    public function test_no_answer_stays_processing_until_the_biller_confirms(): void
    {
        $user = $this->withPin($this->customerWithWallet(50_000_000));
        $amount = $this->postJson('/api/v1/bills/inquiry', ['biller' => 'demo-electricity', 'account' => '5555558'], $this->asUser($user))->json('data.amount_minor');

        $this->postJson('/api/v1/bills/pay', ['biller' => 'demo-electricity', 'account' => '5555558', 'amount_minor' => $amount, 'pin' => '246810'], $this->moneyHeaders($user))
            ->assertCreated()->assertJsonPath('data.status', 'processing');
        // Money held, not refunded on a guess.
        $this->assertSame(50_000_000 - $amount, $user->wallet->fresh()->balance_minor);
        $this->getJson('/api/v1/admin/bill-payments', $this->asUser($this->userWithRole(RoleName::Support)))
            ->assertOk()->assertJsonPath('meta.total', 1);

        $this->travel(3)->minutes();
        $this->artisan('bills:reconcile')->expectsOutput('Paid: 1, refunded: 0, still unknown: 0');
        $this->assertSame('paid', BillPayment::sole()->status);
    }

    public function test_top_ups_allow_any_amount_and_limits_still_apply(): void
    {
        $user = $this->withPin($this->customerWithWallet(100_000_000)); // level 1: 500,000 SYP a day

        $this->postJson('/api/v1/bills/pay', ['biller' => 'demo-mobile', 'account' => '0933123456', 'amount_minor' => 500_000, 'pin' => '246810'], $this->moneyHeaders($user))
            ->assertCreated()->assertJsonPath('data.status', 'paid');
        $this->postJson('/api/v1/bills/pay', ['biller' => 'demo-mobile', 'account' => '0933123456', 'amount_minor' => 60_000_000, 'pin' => '246810'], $this->moneyHeaders($user))
            ->assertStatus(422)->assertJsonPath('error.code', 'limit_daily');
        $this->postJson('/api/v1/bills/pay', ['biller' => 'demo-mobile', 'account' => '0933123456', 'amount_minor' => 500_000, 'pin' => '000000'], $this->moneyHeaders($user))
            ->assertStatus(422)->assertJsonPath('error.code', 'pin_invalid');
    }
}
