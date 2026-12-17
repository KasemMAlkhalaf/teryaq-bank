<?php

namespace Tests\Feature\Merchants;

use App\Modules\Ledger\Services\LedgerVerifier;
use App\Modules\Merchants\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The owner asks for an amount from the app; the customer taps or scans. */
class AppPaymentRequestTest extends TestCase
{
    use MerchantTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['shop.test/*' => Http::response('ok')]);
    }

    public function test_the_owner_asks_the_customer_pays_and_the_owner_sees_it(): void
    {
        ['owner' => $owner, 'merchant' => $merchant] = $this->activeMerchant();
        $customer = $this->withPin($this->customerWithWallet(500_000));

        $asked = $this->postJson('/api/v1/merchants/mine/payments', ['amount_minor' => 100_000, 'description' => 'قهوة'], $this->moneyHeaders($owner, 'receive-0001'))
            ->assertCreated()->assertJsonPath('data.status', 'requires_payment')->assertJsonPath('data.source', 'app')->json('data');
        // A retry is the same request, not a second one.
        $this->postJson('/api/v1/merchants/mine/payments', ['amount_minor' => 100_000, 'description' => 'قهوة'], $this->moneyHeaders($owner, 'receive-0001'))
            ->assertCreated()->assertJsonPath('data.id', $asked['id']);
        $this->postJson('/api/v1/merchants/mine/payments', ['amount_minor' => 200_000], $this->moneyHeaders($owner, 'receive-0001'))->assertStatus(409);

        $this->postJson("/api/v1/pay/intents/{$asked['id']}", ['pin' => '246810'], $this->moneyHeaders($customer, 'tap-00001'))->assertOk();
        $this->getJson("/api/v1/merchants/mine/payments/{$asked['id']}", $this->asUser($owner))
            ->assertOk()->assertJsonPath('data.status', 'succeeded')->assertJsonPath('data.net_minor', 99_000);
        $this->assertSame(99_000, $merchant->wallet->fresh()->balance_minor);

        // Paid once: a second customer touching the same phone pays nothing.
        $late = $this->withPin($this->customerWithWallet(500_000));
        $this->postJson("/api/v1/pay/intents/{$asked['id']}", ['pin' => '246810'], $this->moneyHeaders($late, 'tap-00002'))
            ->assertStatus(409)->assertJsonPath('error.code', 'payment_already_paid');
        $this->assertSame(500_000, $late->wallet->fresh()->balance_minor);
        $this->assertTrue(app(LedgerVerifier::class)->run()['ok']);
    }

    public function test_it_ends_after_five_minutes_or_when_the_owner_cancels(): void
    {
        ['owner' => $owner] = $this->activeMerchant();
        $customer = $this->withPin($this->customerWithWallet(500_000));
        $ask = fn (string $key) => $this->postJson('/api/v1/merchants/mine/payments', ['amount_minor' => 100_000], $this->moneyHeaders($owner, $key))->assertCreated()->json('data.id');
        $pay = fn (string $id, string $key) => $this->postJson("/api/v1/pay/intents/$id", ['pin' => '246810'], $this->moneyHeaders($customer, $key));

        $cancelled = $ask('receive-0001');
        $this->postJson("/api/v1/merchants/mine/payments/$cancelled/cancel", [], $this->asUser($owner))->assertOk()->assertJsonPath('data.status', 'cancelled');
        $pay($cancelled, 'tap-00001')->assertStatus(409)->assertJsonPath('error.code', 'payment_not_payable');

        $old = $ask('receive-0002');
        $this->travel(6)->minutes();
        $pay($old, 'tap-00002')->assertStatus(409)->assertJsonPath('error.code', 'payment_not_payable');
        $this->assertSame(1, app(PaymentService::class)->expireOverdue());
        $this->assertSame(500_000, $customer->wallet->fresh()->balance_minor);
    }

    public function test_only_the_owner_sees_and_cancels_and_server_requests_stay_with_the_server(): void
    {
        ['owner' => $owner, 'secret' => $secret] = $this->activeMerchant();
        ['owner' => $other] = $this->activeMerchant('متجر آخر');
        $customer = $this->customerWithWallet(0);

        $id = $this->postJson('/api/v1/merchants/mine/payments', ['amount_minor' => 100_000], $this->moneyHeaders($owner, 'receive-0001'))->json('data.id');
        $this->getJson("/api/v1/merchants/mine/payments/$id", $this->asUser($other))->assertNotFound();
        $this->postJson("/api/v1/merchants/mine/payments/$id/cancel", [], $this->asUser($other))->assertNotFound();
        $this->postJson('/api/v1/merchants/mine/payments', ['amount_minor' => 100_000], $this->moneyHeaders($customer, 'receive-0002'))
            ->assertNotFound()->assertJsonPath('error.code', 'merchant_not_found');

        $order = $this->postJson('/api/v1/merchant-api/payments', ['amount_minor' => 100_000, 'reference' => 'TM-1'], $this->keyHeaders($secret))->assertCreated()->json('data.id');
        $this->postJson("/api/v1/merchants/mine/payments/$order/cancel", [], $this->asUser($owner))->assertStatus(409);
    }
}
