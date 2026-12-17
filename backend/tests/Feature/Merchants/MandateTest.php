<?php

namespace Tests\Feature\Merchants;

use App\Modules\Ledger\Services\LedgerVerifier;
use App\Modules\Merchants\Models\PaymentIntent;
use App\Modules\Merchants\Models\PaymentMandate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class MandateTest extends TestCase
{
    use MerchantTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['shop.test/*' => Http::response('ok')]);
    }

    private function ask(string $secret, int $max = 150_000, int $days = 25): array
    {
        return $this->postJson('/api/v1/merchant-api/mandates', [
            'max_amount_minor' => $max, 'interval_days' => $days, 'description' => 'اشتراك النادي الشهري', 'reference' => 'member-7',
        ], $this->keyHeaders($secret))->assertCreated()->json('data');
    }

    private function charge(string $secret, string $id, int $amount, ?string $key = null): TestResponse
    {
        return $this->postJson("/api/v1/merchant-api/mandates/$id/charges", ['amount_minor' => $amount, 'reference' => 'renewal'], $this->keyHeaders($secret, $key));
    }

    public function test_the_customer_approves_with_the_pin_and_the_merchant_charges_within_the_limits(): void
    {
        ['merchant' => $merchant, 'secret' => $secret] = $this->activeMerchant('جيم الاختبار');
        $customer = $this->withPin($this->customerWithWallet(500_000));
        $m = $this->ask($secret);
        $this->assertSame('teryaqpay://mandate/'.$m['id'], $m['qr_payload']);

        // Nothing moves before the customer says yes.
        $this->charge($secret, $m['id'], 100_000)->assertStatus(409)->assertJsonPath('error.code', 'mandate_inactive');
        $this->getJson("/api/v1/pay/mandates/{$m['id']}", $this->asUser($customer))
            ->assertOk()->assertJsonPath('data.merchant.name', 'جيم الاختبار')->assertJsonPath('data.approvable', true);
        $this->postJson("/api/v1/pay/mandates/{$m['id']}/approve", ['pin' => '111111'], $this->asUser($customer))
            ->assertStatus(422)->assertJsonPath('error.code', 'pin_invalid');
        $this->postJson("/api/v1/pay/mandates/{$m['id']}/approve", ['pin' => '246810'], $this->asUser($customer))
            ->assertOk()->assertJsonPath('data.status', 'active');
        Http::assertSent(fn ($r) => $r->hasHeader('Teryaq-Event', 'mandate.approved') && $r['data']['id'] === $m['id']);

        $this->charge($secret, $m['id'], 150_001)->assertStatus(422)->assertJsonPath('error.code', 'mandate_amount_exceeded');
        $paid = $this->charge($secret, $m['id'], 150_000, 'renew-2026-12')->assertCreated()
            ->assertJsonPath('data.status', 'succeeded')->assertJsonPath('data.mandate', $m['id'])->json('data');
        // A retry is the same payment; a new charge is too soon.
        $this->charge($secret, $m['id'], 150_000, 'renew-2026-12')->assertCreated()->assertJsonPath('data.id', $paid['id']);
        $this->charge($secret, $m['id'], 100_000)->assertStatus(409)->assertJsonPath('error.code', 'mandate_too_soon');
        $this->assertSame(350_000, $customer->wallet->fresh()->balance_minor);
        $this->assertSame(148_500, $merchant->wallet->fresh()->balance_minor);

        $this->travel(26)->days();
        $this->charge($secret, $m['id'], 150_000)->assertCreated();
        $this->assertSame(200_000, $customer->wallet->fresh()->balance_minor);
        $this->assertTrue(app(LedgerVerifier::class)->run()['ok']);
    }

    public function test_the_customer_stops_it_and_no_charge_works_after_that(): void
    {
        ['secret' => $secret] = $this->activeMerchant();
        $customer = $this->withPin($this->customerWithWallet(500_000));
        $stranger = $this->withPin($this->customerWithWallet(500_000));
        $m = $this->ask($secret);
        $this->postJson("/api/v1/pay/mandates/{$m['id']}/approve", ['pin' => '246810'], $this->asUser($customer))->assertOk();

        // Other people neither see nor stop nor take over this mandate.
        $this->getJson("/api/v1/pay/mandates/{$m['id']}", $this->asUser($stranger))->assertNotFound();
        $this->postJson("/api/v1/pay/mandates/{$m['id']}/approve", ['pin' => '246810'], $this->asUser($stranger))->assertNotFound();
        $this->postJson("/api/v1/pay/mandates/{$m['id']}/revoke", [], $this->asUser($stranger))->assertNotFound();
        ['secret' => $other] = $this->activeMerchant('تاجر آخر');
        $this->charge($other, $m['id'], 100_000)->assertNotFound();

        $this->getJson('/api/v1/pay/mandates', $this->asUser($customer))->assertOk()->assertJsonCount(1, 'data');
        $this->postJson("/api/v1/pay/mandates/{$m['id']}/revoke", [], $this->asUser($customer))->assertOk()->assertJsonPath('data.status', 'revoked');
        Http::assertSent(fn ($r) => $r->hasHeader('Teryaq-Event', 'mandate.revoked') && $r['data']['ended_by'] === 'customer');
        $this->charge($secret, $m['id'], 100_000)->assertStatus(409)->assertJsonPath('error.code', 'mandate_inactive');
        $this->assertSame(500_000, $customer->wallet->fresh()->balance_minor);
    }

    public function test_a_refused_charge_leaves_nothing_behind_and_can_be_tried_again(): void
    {
        ['secret' => $secret] = $this->activeMerchant();
        $customer = $this->withPin($this->customerWithWallet(50_000));
        $m = $this->ask($secret);
        $this->postJson("/api/v1/pay/mandates/{$m['id']}/approve", ['pin' => '246810'], $this->asUser($customer))->assertOk();

        $this->charge($secret, $m['id'], 150_000, 'renew-again')->assertStatus(422)->assertJsonPath('error.code', 'insufficient_funds');
        $this->assertSame(0, PaymentIntent::count());
        $this->assertNull(PaymentMandate::find($m['id'])->last_charged_at);

        $this->deposit($customer->wallet, 200_000);
        $this->charge($secret, $m['id'], 150_000, 'renew-again')->assertCreated();
    }

    public function test_an_old_request_cannot_be_approved(): void
    {
        ['secret' => $secret] = $this->activeMerchant();
        $customer = $this->withPin($this->customerWithWallet(500_000));
        $m = $this->ask($secret);
        $this->travel(25)->hours();
        $this->postJson("/api/v1/pay/mandates/{$m['id']}/approve", ['pin' => '246810'], $this->asUser($customer))
            ->assertStatus(409)->assertJsonPath('error.code', 'mandate_not_pending');
        $this->getJson("/api/v1/merchant-api/mandates/{$m['id']}", $this->keyHeaders($secret))->assertJsonPath('data.status', 'expired');
    }
}
