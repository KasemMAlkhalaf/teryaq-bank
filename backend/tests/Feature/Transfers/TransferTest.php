<?php

namespace Tests\Feature\Transfers;

use App\Modules\Ledger\Models\JournalEntry;
use App\Modules\Ledger\Services\LedgerVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransferTest extends TestCase
{
    use RefreshDatabase;

    public function test_preview_masks_the_recipient_and_moves_nothing(): void
    {
        $rami = $this->withPin($this->customerWithWallet(1_000_000, ['name' => 'رامي حداد']));
        $this->customerWithWallet(0, ['name' => 'سارة محمود', 'phone' => '+963933123456']);

        $this->postJson('/api/v1/transfers/preview', ['to' => '0933 123 456', 'amount_minor' => 250_000], $this->asUser($rami))
            ->assertOk()
            ->assertJsonPath('data.recipient.name', 'سارة م.')
            ->assertJsonPath('data.fee_minor', 0)
            ->assertJsonPath('data.total_minor', 250_000)
            ->assertJsonPath('data.balance_after_minor', 750_000)
            ->assertJsonPath('data.remaining.daily_out_minor', config('bank.kyc.levels.1.daily_out_minor'));
        $this->assertSame(1, JournalEntry::count()); // only the test deposit
    }

    public function test_a_transfer_by_phone_needs_the_pin_and_shows_on_both_statements(): void
    {
        $rami = $this->withPin($this->customerWithWallet(1_000_000, ['name' => 'رامي حداد']));
        $sara = $this->customerWithWallet(0, ['name' => 'سارة محمود', 'phone' => '+963933123456']);

        $this->postJson('/api/v1/transfers', ['to' => '0933123456', 'amount_minor' => 300_000, 'pin' => '111222'], $this->moneyHeaders($rami))
            ->assertStatus(422)->assertJsonPath('error.code', 'pin_invalid');
        $this->assertSame(1_000_000, $rami->wallet->fresh()->balance_minor);

        $receipt = $this->postJson('/api/v1/transfers', ['to' => '٠٩٣٣١٢٣٤٥٦', 'amount_minor' => 300_000, 'note' => 'إيجار', 'pin' => '246810'], $this->moneyHeaders($rami))
            ->assertCreated()
            ->assertJsonPath('data.amount_minor', 300_000)
            ->assertJsonPath('data.balance_after_minor', 700_000)
            ->assertJsonPath('data.to.name', 'سارة م.');

        $this->assertSame(300_000, $sara->wallet->fresh()->balance_minor);
        $this->getJson('/api/v1/wallet/transactions', $this->asUser($sara))
            ->assertJsonPath('data.0.reference', $receipt->json('data.reference'))
            ->assertJsonPath('data.0.flow', 'in')
            ->assertJsonPath('data.0.counterparty.name', 'رامي ح.')
            ->assertJsonPath('data.0.note', 'إيجار');
        $this->getJson('/api/v1/wallet/transactions', $this->asUser($rami))
            ->assertJsonPath('data.0.flow', 'out')
            ->assertJsonPath('data.0.counterparty.name', 'سارة م.');
        $this->assertTrue(app(LedgerVerifier::class)->run()['ok']);
    }

    public function test_retries_with_the_same_key_pay_once_and_the_key_is_required(): void
    {
        $rami = $this->withPin($this->customerWithWallet(1_000_000));
        $sara = $this->customerWithWallet();
        $body = ['to' => $sara->wallet->number, 'amount_minor' => 100_000, 'pin' => '246810'];

        $this->postJson('/api/v1/transfers', $body, $this->asUser($rami))
            ->assertStatus(400)->assertJsonPath('error.code', 'idempotency_key_required');

        $first = $this->postJson('/api/v1/transfers', $body, $this->moneyHeaders($rami, 'pay-sara-0001'))->assertCreated();
        $again = $this->postJson('/api/v1/transfers', $body, $this->moneyHeaders($rami, 'pay-sara-0001'))->assertCreated();
        $this->assertSame($first->json('data.reference'), $again->json('data.reference'));
        $this->assertSame(100_000, $sara->wallet->fresh()->balance_minor);

        $this->postJson('/api/v1/transfers', [...$body, 'amount_minor' => 200_000], $this->moneyHeaders($rami, 'pay-sara-0001'))
            ->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');
    }

    public function test_recipient_errors(): void
    {
        $rami = $this->withPin($this->customerWithWallet(1_000_000));
        $h = $this->asUser($rami);
        $number = $rami->wallet->number;
        $typo = substr($number, 0, -1).((int) substr($number, -1) + 1) % 10;

        $this->postJson('/api/v1/transfers/preview', ['to' => $typo, 'amount_minor' => 50_000], $h)->assertJsonPath('error.code', 'wallet_number_invalid');
        $this->postJson('/api/v1/transfers/preview', ['to' => '0944000000', 'amount_minor' => 50_000], $h)->assertStatus(404)->assertJsonPath('error.code', 'recipient_not_found');
        $this->postJson('/api/v1/transfers/preview', ['to' => 'hello', 'amount_minor' => 50_000], $h)->assertJsonPath('error.code', 'recipient_invalid');
        $this->postJson('/api/v1/transfers/preview', ['to' => $number, 'amount_minor' => 50_000], $h)->assertJsonPath('error.code', 'self_transfer');
        $this->postJson('/api/v1/transfers/preview', ['to' => $rami->phone, 'amount_minor' => 50], $h)->assertJsonPath('error.code', 'amount_too_small');
    }

    public function test_balance_and_daily_and_monthly_limits_are_enforced(): void
    {
        $rami = $this->withPin($this->customerWithWallet(150_000_000)); // level 1: 500,000 SYP a day
        $sara = $this->customerWithWallet(0, ['kyc_level' => 2]);
        $send = fn (int $amount) => $this->postJson('/api/v1/transfers', ['to' => $sara->phone, 'amount_minor' => $amount, 'pin' => '246810'], $this->moneyHeaders($rami));

        $send(200_000_000)->assertStatus(422)->assertJsonPath('error.code', 'insufficient_funds');
        $send(30_000_000)->assertCreated();
        $send(25_000_000)->assertStatus(422)
            ->assertJsonPath('error.code', 'limit_daily')
            ->assertJsonPath('error.details.remaining_minor', 20_000_000);
        $send(20_000_000)->assertCreated();

        $this->travel(1)->days();
        $send(10_000_000)->assertCreated();
        $this->assertSame(90_000_000, $rami->wallet->fresh()->balance_minor);
    }

    public function test_the_recipients_level_caps_their_balance(): void
    {
        $rami = $this->withPin($this->customerWithWallet(40_000_000, ['kyc_level' => 2]));
        $sara = $this->customerWithWallet(190_000_000); // level 1: holds at most 2,000,000 SYP

        $this->postJson('/api/v1/transfers', ['to' => $sara->phone, 'amount_minor' => 20_000_000, 'pin' => '246810'], $this->moneyHeaders($rami))
            ->assertStatus(422)->assertJsonPath('error.code', 'recipient_limit');
        $this->postJson('/api/v1/transfers', ['to' => $sara->phone, 'amount_minor' => 10_000_000, 'pin' => '246810'], $this->moneyHeaders($rami))
            ->assertCreated();
    }

    public function test_a_security_hold_or_a_frozen_wallet_stops_sending_but_not_receiving(): void
    {
        $rami = $this->withPin($this->customerWithWallet(1_000_000));
        $sara = $this->withPin($this->customerWithWallet(1_000_000));
        $rami->forceFill(['security_hold_until' => now()->addHours(5)])->save();

        $this->postJson('/api/v1/transfers', ['to' => $sara->phone, 'amount_minor' => 100_000, 'pin' => '246810'], $this->moneyHeaders($rami))
            ->assertForbidden()->assertJsonPath('error.code', 'security_hold');
        $this->postJson('/api/v1/transfers', ['to' => $rami->phone, 'amount_minor' => 100_000, 'pin' => '246810'], $this->moneyHeaders($sara))
            ->assertCreated();

        $sara->wallet->forceFill(['status' => 'frozen'])->save();
        $this->postJson('/api/v1/transfers', ['to' => $rami->phone, 'amount_minor' => 100_000, 'pin' => '246810'], $this->moneyHeaders($sara))
            ->assertStatus(409)->assertJsonPath('error.code', 'account_frozen');
        $this->travel(6)->hours();
        $this->postJson('/api/v1/transfers', ['to' => $sara->phone, 'amount_minor' => 100_000, 'pin' => '246810'], $this->moneyHeaders($rami))
            ->assertStatus(409)->assertJsonPath('error.code', 'recipient_unavailable');
    }

    public function test_without_a_pin_nothing_can_be_sent(): void
    {
        $rami = $this->customerWithWallet(1_000_000);
        $sara = $this->customerWithWallet();

        $this->postJson('/api/v1/transfers', ['to' => $sara->phone, 'amount_minor' => 100_000, 'pin' => '246810'], $this->moneyHeaders($rami))
            ->assertStatus(409)->assertJsonPath('error.code', 'pin_not_set');
    }
}
