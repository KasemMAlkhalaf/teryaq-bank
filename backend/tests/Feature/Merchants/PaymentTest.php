<?php

namespace Tests\Feature\Merchants;

use App\Modules\Ledger\Services\LedgerVerifier;
use App\Modules\Merchants\Models\PaymentIntent;
use App\Modules\Merchants\Models\WebhookDelivery;
use App\Modules\Merchants\Services\Webhooks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaymentTest extends TestCase
{
    use MerchantTestHelpers, RefreshDatabase;

    /** What the merchant's webhook endpoint answers. */
    private int $hookStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['shop.test/*' => fn () => Http::response('x', $this->hookStatus)]);
    }

    public function test_a_merchant_server_creates_a_payment_and_a_customer_pays_it_by_qr(): void
    {
        ['merchant' => $merchant, 'secret' => $secret, 'webhook_secret' => $whsec] = $this->activeMerchant('متجر ترياق التجريبي');
        $customer = $this->withPin($this->customerWithWallet(1_000_000));

        $intent = $this->postJson('/api/v1/merchant-api/payments', ['amount_minor' => 250_000, 'reference' => 'TM-1001', 'description' => 'طلب رقم TM-1001'], $this->keyHeaders($secret, 'order-TM-1001'))
            ->assertCreated()
            ->assertJsonPath('data.status', 'requires_payment')
            ->json('data');
        $this->assertSame('teryaqpay://pay/'.$intent['id'], $intent['qr_payload']);
        // The same key again (the market's retry) returns the same payment.
        $this->postJson('/api/v1/merchant-api/payments', ['amount_minor' => 250_000, 'reference' => 'TM-1001'], $this->keyHeaders($secret, 'order-TM-1001'))
            ->assertCreated()->assertJsonPath('data.id', $intent['id']);

        // What the app shows after scanning.
        $this->getJson("/api/v1/pay/intents/{$intent['id']}", $this->asUser($customer))
            ->assertOk()->assertJsonPath('data.merchant.name', 'متجر ترياق التجريبي')->assertJsonPath('data.payable', true);

        $this->postJson("/api/v1/pay/intents/{$intent['id']}", ['pin' => '111111'], $this->moneyHeaders($customer))
            ->assertStatus(422)->assertJsonPath('error.code', 'pin_invalid');
        $receipt = $this->postJson("/api/v1/pay/intents/{$intent['id']}", ['pin' => '246810'], $this->moneyHeaders($customer, 'pay-key-0001'))
            ->assertOk()->assertJsonPath('data.amount_minor', 250_000)->assertJsonPath('data.balance_after_minor', 750_000);
        $this->postJson("/api/v1/pay/intents/{$intent['id']}", ['pin' => '246810'], $this->moneyHeaders($customer, 'pay-key-0001'))
            ->assertOk()->assertJsonPath('data.reference', $receipt->json('data.reference')); // retry
        $this->postJson("/api/v1/pay/intents/{$intent['id']}", ['pin' => '246810'], $this->moneyHeaders($customer, 'pay-key-0002'))
            ->assertStatus(409)->assertJsonPath('error.code', 'payment_already_paid');

        // 1% merchant fee; the customer pays none.
        $this->assertSame(247_500, $merchant->wallet->fresh()->balance_minor);
        $this->assertSame(2_500, $this->system('SYS-FEES')->balance_minor);
        $this->getJson("/api/v1/merchant-api/payments/{$intent['id']}", $this->keyHeaders($secret))
            ->assertJsonPath('data.status', 'succeeded')->assertJsonPath('data.net_minor', 247_500);
        $this->getJson('/api/v1/wallet/transactions', $this->asUser($customer))
            ->assertJsonPath('data.0.type', 'payment')->assertJsonPath('data.0.counterparty.name', 'متجر ترياق التجريبي');

        // The webhook went out, signed with the key's secret.
        Http::assertSent(function (HttpRequest $r) use ($whsec, $intent) {
            if ($r->url() !== 'https://shop.test/hooks' || $r->header('Teryaq-Event')[0] !== 'payment.succeeded') {
                return false;
            }
            preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $r->header('Teryaq-Signature')[0], $m);

            return hash_equals(hash_hmac('sha256', $m[1].'.'.$r->body(), $whsec), $m[2])
                && $r['data']['id'] === $intent['id'] && $r['data']['reference'] === 'TM-1001';
        });
        $this->assertSame('delivered', WebhookDelivery::first()->status);
        $this->assertTrue(app(LedgerVerifier::class)->run()['ok']);
    }

    public function test_paying_a_shop_qr_with_a_typed_amount(): void
    {
        ['merchant' => $merchant, 'owner' => $owner] = $this->activeMerchant('بقالة الحي');
        $customer = $this->withPin($this->customerWithWallet(500_000));

        $this->getJson("/api/v1/pay/merchants/{$merchant->code}", $this->asUser($customer))->assertJsonPath('data.name', 'بقالة الحي');
        $this->postJson("/api/v1/pay/merchants/{$merchant->code}", ['amount_minor' => 120_000, 'note' => 'خضار', 'pin' => '246810'], $this->moneyHeaders($customer, 'shop-key-0001'))
            ->assertOk()->assertJsonPath('data.merchant', 'بقالة الحي');
        $this->postJson("/api/v1/pay/merchants/{$merchant->code}", ['amount_minor' => 120_000, 'note' => 'خضار', 'pin' => '246810'], $this->moneyHeaders($customer, 'shop-key-0001'))
            ->assertOk(); // retry: paid once
        $this->assertSame(380_000, $customer->wallet->fresh()->balance_minor);
        $this->assertSame(1, PaymentIntent::where('source', 'qr_static')->count());

        // The owner can't pay their own shop; unknown codes are 404.
        $this->postJson("/api/v1/pay/merchants/{$merchant->code}", ['amount_minor' => 50_000, 'pin' => '135792'], $this->moneyHeaders($owner))
            ->assertStatus(422)->assertJsonPath('error.code', 'self_payment');
        $this->getJson('/api/v1/pay/merchants/NOPE1234', $this->asUser($customer))->assertNotFound();
    }

    public function test_limits_balance_and_expiry_apply_to_payments(): void
    {
        ['secret' => $secret] = $this->activeMerchant();
        $customer = $this->withPin($this->customerWithWallet(100_000_000)); // level 1: 500,000 SYP a day
        $make = fn (int $amount, array $extra = []) => $this->postJson('/api/v1/merchant-api/payments', ['amount_minor' => $amount] + $extra, $this->keyHeaders($secret))->json('data.id');

        $this->postJson('/api/v1/pay/intents/'.$make(150_000_000), ['pin' => '246810'], $this->moneyHeaders($customer))
            ->assertStatus(422)->assertJsonPath('error.code', 'insufficient_funds');
        $this->postJson('/api/v1/pay/intents/'.$make(60_000_000), ['pin' => '246810'], $this->moneyHeaders($customer))
            ->assertStatus(422)->assertJsonPath('error.code', 'limit_daily');

        $old = $make(10_000, ['expires_in_minutes' => 5]);
        $this->travel(6)->minutes();
        $this->postJson("/api/v1/pay/intents/$old", ['pin' => '246810'], $this->moneyHeaders($customer))
            ->assertStatus(409)->assertJsonPath('error.code', 'payment_not_payable');
        $this->artisan('payments:expire')->expectsOutput('Expired: 1'); // the other two still have time
        $this->assertSame('expired', PaymentIntent::find($old)->status);
        app(Webhooks::class)->flush();
        $this->assertSame(1, WebhookDelivery::where('event', 'payment.expired')->count());
    }

    public function test_a_merchant_only_sees_its_own_payments_and_can_cancel_unpaid_ones(): void
    {
        ['secret' => $a] = $this->activeMerchant('أ');
        ['secret' => $b] = $this->activeMerchant('ب');
        $id = $this->postJson('/api/v1/merchant-api/payments', ['amount_minor' => 50_000], $this->keyHeaders($a))->json('data.id');

        $this->getJson("/api/v1/merchant-api/payments/$id", $this->keyHeaders($b))->assertNotFound();
        $this->postJson("/api/v1/merchant-api/payments/$id/cancel", [], $this->keyHeaders($b))->assertNotFound();
        $this->postJson("/api/v1/merchant-api/payments/$id/cancel", [], $this->keyHeaders($a))->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->postJson("/api/v1/pay/intents/$id", ['pin' => '246810'], $this->moneyHeaders($this->withPin($this->customerWithWallet(100_000))))
            ->assertStatus(409);
    }

    public function test_failed_webhooks_are_retried_with_backoff_then_given_up(): void
    {
        $this->hookStatus = 503;
        ['merchant' => $merchant, 'secret' => $secret] = $this->activeMerchant();
        $id = $this->postJson('/api/v1/merchant-api/payments', ['amount_minor' => 50_000], $this->keyHeaders($secret))->json('data.id');
        $this->postJson("/api/v1/pay/intents/$id", ['pin' => '246810'], $this->moneyHeaders($this->withPin($this->customerWithWallet(100_000))))->assertOk();

        $delivery = WebhookDelivery::firstOrFail();
        $this->assertSame(['pending', 1, 503], [$delivery->status, $delivery->attempts, $delivery->last_response_code]);
        $this->assertTrue($delivery->next_attempt_at->between(now()->addSeconds(50), now()->addSeconds(70)));

        foreach ([1, 5, 30, 120, 360, 1440] as $minutes) {
            $this->travel($minutes + 1)->minutes();
            $this->artisan('webhooks:deliver');
        }
        $delivery->refresh();
        $this->assertSame(['failed', 7], [$delivery->status, $delivery->attempts]);
        $this->assertSame('succeeded', PaymentIntent::find($id)->status); // the payment itself stands
        $this->assertTrue($merchant->exists);
    }
}
