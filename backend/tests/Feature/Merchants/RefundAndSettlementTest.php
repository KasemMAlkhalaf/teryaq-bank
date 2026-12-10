<?php

namespace Tests\Feature\Merchants;

use App\Modules\Identity\Models\User;
use App\Modules\Ledger\Services\LedgerVerifier;
use App\Modules\Merchants\Models\WebhookDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RefundAndSettlementTest extends TestCase
{
    use MerchantTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['shop.test/*' => Http::response('ok', 200)]);
    }

    /** @return array{0: array, 1: User, 2: string} merchant data, customer, paid intent id */
    private function paid(int $amount = 1_000_000): array
    {
        $m = $this->activeMerchant();
        $customer = $this->withPin($this->customerWithWallet(2_000_000));
        $id = $this->postJson('/api/v1/merchant-api/payments', ['amount_minor' => $amount, 'reference' => 'TM-9'], $this->keyHeaders($m['secret']))->json('data.id');
        $this->postJson("/api/v1/pay/intents/$id", ['pin' => '246810'], $this->moneyHeaders($customer))->assertOk();

        return [$m, $customer, $id];
    }

    public function test_partial_then_full_refund_returns_money_and_the_fee_share(): void
    {
        [$m, $customer, $id] = $this->paid(1_000_000); // fee 10,000 → merchant 990,000
        $wallet = $m['merchant']->wallet;

        $this->postJson("/api/v1/merchant-api/payments/$id/refunds", ['amount_minor' => 400_000, 'reason' => 'قطعة ناقصة'], $this->keyHeaders($m['secret'], 'refund-key-0001'))
            ->assertCreated()->assertJsonPath('data.amount_minor', 400_000);
        $this->postJson("/api/v1/merchant-api/payments/$id/refunds", ['amount_minor' => 400_000, 'reason' => 'قطعة ناقصة'], $this->keyHeaders($m['secret'], 'refund-key-0001'))
            ->assertCreated(); // retry: once
        $this->assertSame(1_400_000, $customer->wallet->fresh()->balance_minor);
        $this->assertSame(990_000 - 396_000, $wallet->fresh()->balance_minor); // 4,000 of the fee came back from the bank
        $this->assertSame(6_000, $this->system('SYS-FEES')->balance_minor);

        $this->postJson("/api/v1/merchant-api/payments/$id/refunds", ['amount_minor' => 700_000, 'reason' => 'أكثر من المدفوع'], $this->keyHeaders($m['secret']))
            ->assertStatus(422)->assertJsonPath('error.code', 'refund_too_large')->assertJsonPath('error.details.refundable_minor', 600_000);
        $this->postJson("/api/v1/merchant-api/payments/$id/refunds", ['amount_minor' => 600_000, 'reason' => 'إلغاء الطلب'], $this->keyHeaders($m['secret']))
            ->assertCreated();

        // Fully refunded: everyone is back where they started.
        $this->assertSame(2_000_000, $customer->wallet->fresh()->balance_minor);
        $this->assertSame(0, $wallet->fresh()->balance_minor);
        $this->assertSame(0, $this->system('SYS-FEES')->balance_minor);
        $this->getJson("/api/v1/merchant-api/payments/$id", $this->keyHeaders($m['secret']))
            ->assertJsonPath('data.refunded_minor', 1_000_000)->assertJsonCount(2, 'data.refunds');
        $this->assertSame(2, WebhookDelivery::where('event', 'refund.succeeded')->count());
        $this->assertDatabaseRejects(fn () => DB::table('payment_intents')->where('id', $id)->update(['refunded_minor' => 1_000_001]));
        $this->assertTrue(app(LedgerVerifier::class)->run()['ok']);
    }

    public function test_a_merchant_that_paid_out_can_not_refund_beyond_its_balance(): void
    {
        [$m, , $id] = $this->paid(1_000_000);
        $this->postJson('/api/v1/merchants/mine/payouts', ['amount_minor' => 990_000, 'pin' => '135792'], $this->moneyHeaders($m['owner']))->assertCreated();

        $this->postJson("/api/v1/merchant-api/payments/$id/refunds", ['amount_minor' => 500_000, 'reason' => 'إرجاع'], $this->keyHeaders($m['secret']))
            ->assertStatus(422)->assertJsonPath('error.code', 'insufficient_funds');
        $this->assertSame(990_000, $m['owner']->wallet->fresh()->balance_minor);
    }

    public function test_the_owner_refunds_from_the_app_with_the_pin(): void
    {
        [$m, $customer, $id] = $this->paid(200_000);

        $this->postJson("/api/v1/merchants/mine/payments/$id/refunds", ['amount_minor' => 50_000, 'reason' => 'خصم', 'pin' => '000000'], $this->moneyHeaders($m['owner']))
            ->assertStatus(422)->assertJsonPath('error.code', 'pin_invalid');
        $this->postJson("/api/v1/merchants/mine/payments/$id/refunds", ['amount_minor' => 50_000, 'reason' => 'خصم', 'pin' => '135792'], $this->moneyHeaders($m['owner']))
            ->assertCreated();
        $this->assertSame(1_850_000, $customer->wallet->fresh()->balance_minor);
    }

    public function test_the_daily_settlement_and_payout(): void
    {
        [$m, $customer] = $this->paid(1_000_000);
        $id2 = $this->postJson('/api/v1/merchant-api/payments', ['amount_minor' => 500_000], $this->keyHeaders($m['secret']))->json('data.id');
        $this->postJson("/api/v1/pay/intents/$id2", ['pin' => '246810'], $this->moneyHeaders($customer))->assertOk();
        $this->postJson("/api/v1/merchant-api/payments/$id2/refunds", ['amount_minor' => 100_000, 'reason' => 'خصم'], $this->keyHeaders($m['secret']))->assertCreated();

        $h = $this->asUser($m['owner']);
        $this->postJson('/api/v1/merchants/mine/payouts', ['amount_minor' => 300_000, 'pin' => '135792'], $this->moneyHeaders($m['owner']))->assertCreated();

        $today = now(config('bank.timezone'))->toDateString();
        $this->getJson("/api/v1/merchants/mine/settlement?date=$today", $h)
            ->assertOk()
            ->assertJsonPath('data.payments.count', 2)
            ->assertJsonPath('data.payments.gross_minor', 1_500_000)
            ->assertJsonPath('data.payments.fees_minor', 15_000)
            ->assertJsonPath('data.refunds.amount_minor', 100_000)
            ->assertJsonPath('data.refunds.fees_returned_minor', 1_000)
            ->assertJsonPath('data.net_minor', 1_500_000 - 15_000 - 99_000)
            ->assertJsonPath('data.payouts_minor', 300_000)
            ->assertJsonPath('data.balance_minor', 1_386_000 - 300_000);
        $this->getJson('/api/v1/merchants/mine/settlement?date=2020-01-01', $h)->assertJsonPath('data.payments.count', 0);
    }
}
