<?php

namespace Tests\Feature\Agents;

use App\Modules\Agents\AgentService;
use App\Modules\Agents\Models\CashOutRequest;
use App\Modules\Identity\Enums\RoleName;
use App\Modules\Identity\Models\User;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Services\LedgerVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AgentTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: User, 1: LedgerAccount} an agent with [float] minor units of float, PIN 135792 */
    private function agent(int $float = 100_000_000): array
    {
        $user = $this->withPin($this->customerWithWallet(), '135792');
        $account = app(AgentService::class)->register($user, 'محل اختبار', $this->userWithRole(RoleName::Admin));
        if ($float > 0) {
            $this->deposit($account, $float);
        }

        return [$user->fresh(), $account->fresh()];
    }

    public function test_finance_registers_an_agent_and_customers_can_not_use_the_agent_api(): void
    {
        $user = $this->customerWithWallet();
        $finance = $this->userWithRole(RoleName::Finance);

        $this->postJson('/api/v1/admin/agents', ['user_id' => $user->id, 'business_name' => 'محل الأمل'], $this->asUser($this->userWithRole(RoleName::Support)))
            ->assertForbidden();
        $this->postJson('/api/v1/admin/agents', ['user_id' => $user->id, 'business_name' => 'محل الأمل'], $this->asUser($finance))
            ->assertCreated()->assertJsonPath('data.type', 'agent_wallet')->assertJsonPath('data.name', 'محل الأمل');
        $this->postJson('/api/v1/admin/agents', ['user_id' => $user->id, 'business_name' => 'مرة ثانية'], $this->asUser($finance))
            ->assertStatus(409);

        $this->getJson('/api/v1/agent', $this->asUser($user->fresh()))->assertOk()->assertJsonPath('data.balance_minor', 0);
        $this->getJson('/api/v1/agent', $this->asUser($this->customerWithWallet()))->assertForbidden();
    }

    public function test_cash_in_moves_float_to_the_customer(): void
    {
        [$agent, $float] = $this->agent(10_000_000);
        $customer = $this->customerWithWallet(0, ['name' => 'سارة محمود']);

        $this->postJson('/api/v1/agent/cash-in', ['to' => $customer->phone, 'amount_minor' => 4_000_000, 'pin' => '135792'], $this->moneyHeaders($agent))
            ->assertCreated()
            ->assertJsonPath('data.customer.name', 'سارة م.')
            ->assertJsonPath('data.float_balance_after_minor', 6_000_000);
        $this->assertSame(4_000_000, $customer->wallet->fresh()->balance_minor);
        $this->getJson('/api/v1/wallet/transactions', $this->asUser($customer))
            ->assertJsonPath('data.0.type', 'deposit')
            ->assertJsonPath('data.0.counterparty.name', 'محل اختبار');

        $this->postJson('/api/v1/agent/cash-in', ['to' => $customer->phone, 'amount_minor' => 7_000_000, 'pin' => '135792'], $this->moneyHeaders($agent))
            ->assertStatus(422)->assertJsonPath('error.code', 'insufficient_float');
        $this->postJson('/api/v1/agent/cash-in', ['to' => $customer->phone, 'amount_minor' => 1_000_000, 'pin' => '000001'], $this->moneyHeaders($agent))
            ->assertStatus(422)->assertJsonPath('error.code', 'pin_invalid');
        $this->assertSame(6_000_000, $float->fresh()->balance_minor);
    }

    public function test_a_full_cash_out_hold_code_agent_payout_and_fee(): void
    {
        [$agent, $float] = $this->agent(0);
        $customer = $this->withPin($this->customerWithWallet(5_000_000));

        // 1% fee, at least 500 SYP: 20,000 SYP costs 500 SYP.
        $this->postJson('/api/v1/withdrawals/quote', ['amount_minor' => 2_000_000], $this->asUser($customer))
            ->assertJsonPath('data.fee_minor', 50_000);
        $created = $this->postJson('/api/v1/withdrawals', ['amount_minor' => 2_000_000, 'pin' => '246810'], $this->moneyHeaders($customer, 'cashout-0001'))
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.total_minor', 2_050_000);
        $code = $created->json('data.code');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        // The money is held at once: it can't be spent twice.
        $this->assertSame(2_950_000, $customer->wallet->fresh()->balance_minor);
        $this->assertSame(2_050_000, $this->system('SYS-CASHOUT-HOLD')->balance_minor);
        // A retry of the request returns the same withdrawal, not a second hold.
        $this->postJson('/api/v1/withdrawals', ['amount_minor' => 2_000_000, 'pin' => '246810'], $this->moneyHeaders($customer, 'cashout-0001'))
            ->assertCreated()->assertJsonPath('data.id', $created->json('data.id'));
        $this->assertSame(2_950_000, $customer->wallet->fresh()->balance_minor);

        $payout = ['phone' => $customer->phone, 'code' => $code, 'amount_minor' => 2_000_000, 'pin' => '135792'];
        $this->postJson('/api/v1/agent/cash-out', [...$payout, 'amount_minor' => 2_500_000], $this->moneyHeaders($agent))
            ->assertStatus(422)->assertJsonPath('error.code', 'code_invalid');
        $this->postJson('/api/v1/agent/cash-out', $payout, $this->moneyHeaders($agent, 'payout-0001'))
            ->assertOk()
            ->assertJsonPath('data.pay_cash_minor', 2_000_000)
            ->assertJsonPath('data.float_balance_after_minor', 2_000_000);
        $this->postJson('/api/v1/agent/cash-out', $payout, $this->moneyHeaders($agent, 'payout-0001'))->assertOk(); // retry
        $this->postJson('/api/v1/agent/cash-out', $payout, $this->moneyHeaders($agent, 'payout-0002'))
            ->assertStatus(422); // the code is used up

        $this->assertSame(2_000_000, $float->fresh()->balance_minor);
        $this->assertSame(50_000, $this->system('SYS-FEES')->balance_minor);
        $this->assertSame(0, $this->system('SYS-CASHOUT-HOLD')->balance_minor);
        $this->getJson('/api/v1/withdrawals', $this->asUser($customer))
            ->assertJsonPath('data.0.status', 'completed')
            ->assertJsonPath('data.0.code', null);
        $this->assertTrue(app(LedgerVerifier::class)->run()['ok']);
    }

    public function test_cancelled_expired_and_guessed_codes_return_the_money(): void
    {
        [$agent] = $this->agent(0);
        $customer = $this->withPin($this->customerWithWallet(10_000_000));
        $ask = fn () => $this->postJson('/api/v1/withdrawals', ['amount_minor' => 1_000_000, 'pin' => '246810'], $this->moneyHeaders($customer))->assertCreated()->json('data');

        // Cancelled by the customer.
        $one = $ask();
        $this->postJson("/api/v1/withdrawals/{$one['id']}/cancel", [], $this->asUser($customer))->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(10_000_000, $customer->wallet->fresh()->balance_minor);
        // Someone else's withdrawal can't be cancelled.
        $two = $ask();
        $this->postJson("/api/v1/withdrawals/{$two['id']}/cancel", [], $this->asUser($this->customerWithWallet()))->assertNotFound();

        // Expired after 30 minutes.
        $this->travel(31)->minutes();
        $this->artisan('cashouts:expire')->expectsOutput('Released: 1');
        $this->assertSame('expired', CashOutRequest::find($two['id'])->status);
        $this->assertSame(10_000_000, $customer->wallet->fresh()->balance_minor);

        // Five wrong codes cancel it.
        $three = $ask();
        foreach (range(1, 5) as $_) {
            $wrong = $three['code'] === '000000' ? '111111' : '000000';
            $this->postJson('/api/v1/agent/cash-out', ['phone' => $customer->phone, 'code' => $wrong, 'amount_minor' => 1_000_000, 'pin' => '135792'], $this->moneyHeaders($agent))
                ->assertStatus(422);
        }
        $this->assertSame('cancelled', CashOutRequest::find($three['id'])->status);
        $this->assertSame(10_000_000, $customer->wallet->fresh()->balance_minor);
        $this->assertSame(0, $this->system('SYS-CASHOUT-HOLD')->balance_minor);

        // Released withdrawals give the daily allowance back.
        $this->postJson('/api/v1/transfers/preview', ['to' => $agent->phone, 'amount_minor' => 100_000], $this->asUser($customer))
            ->assertJsonPath('data.remaining.daily_out_minor', config('bank.kyc.levels.1.daily_out_minor'));
        $this->assertTrue(app(LedgerVerifier::class)->run()['ok']);
    }

    public function test_float_is_bought_through_the_two_person_rule(): void
    {
        [, $float] = $this->agent(0);
        $finance = $this->userWithRole(RoleName::Finance);
        $other = $this->userWithRole(RoleName::Finance);

        $id = $this->postJson('/api/v1/admin/ledger/requests', [
            'type' => 'agent_float',
            'payload' => ['account' => $float->number, 'amount_minor' => 30_000_000, 'bank_receipt' => 'R-778'],
            'reason' => 'إيداع نقدي في الفرع',
        ], $this->asUser($finance))->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
        $this->assertSame(0, $float->fresh()->balance_minor);

        $this->postJson("/api/v1/admin/ledger/requests/$id/approve", [], $this->asUser($finance))
            ->assertForbidden()->assertJsonPath('error.code', 'four_eyes');
        $this->postJson("/api/v1/admin/ledger/requests/$id/approve", [], $this->asUser($this->userWithRole(RoleName::Compliance)))
            ->assertForbidden(); // no ledger.approve
        $this->postJson("/api/v1/admin/ledger/requests/$id/approve", ['note' => 'طابق الإيصال'], $this->asUser($other))
            ->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.entry', fn ($r) => str_starts_with($r, 'TB'));
        $this->assertSame(30_000_000, $float->fresh()->balance_minor);

        $this->postJson("/api/v1/admin/ledger/requests/$id/approve", [], $this->asUser($other))->assertStatus(409);
        $this->postJson('/api/v1/admin/ledger/requests', ['type' => 'agent_float', 'payload' => ['account' => $this->customerWithWallet()->wallet->number, 'amount_minor' => 5, 'bank_receipt' => 'x'], 'reason' => 'خطأ متعمد'], $this->asUser($finance))
            ->assertStatus(422)->assertJsonPath('error.details.account.0', 'الحساب ليس رصيد وكيل.');
    }
}
