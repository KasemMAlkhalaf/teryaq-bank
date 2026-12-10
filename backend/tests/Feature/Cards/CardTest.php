<?php

namespace Tests\Feature\Cards;

use App\Modules\Cards\Models\Card;
use App\Modules\Identity\Enums\RoleName;
use App\Modules\Ledger\Services\LedgerVerifier;
use App\Modules\Merchants\Services\Webhooks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CardTest extends TestCase
{
    use RefreshDatabase;

    private function issuer(string $type, array $data, string $secret = 'test_card_secret')
    {
        $body = json_encode(['type' => $type, 'data' => $data]);
        $t = now()->getTimestamp();

        return $this->call('POST', '/api/v1/card-issuer/events', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ISSUER_SIGNATURE' => Webhooks::signature($secret, $t, $body),
        ], $body);
    }

    private function card(int $balance = 10_000_000): Card
    {
        $user = $this->withPin($this->customerWithWallet($balance, ['kyc_level' => 2]));
        $id = $this->postJson('/api/v1/cards', ['pin' => '246810'], $this->asUser($user))->assertCreated()->json('data.id');

        return Card::findOrFail($id);
    }

    private function buy(Card $card, int $amount, ?string $auth = null)
    {
        return $this->issuer('authorization.request', [
            'authorization_id' => $auth ?? 'auth_'.uniqid(), 'card_token' => $card->issuer_token,
            'amount_minor' => $amount, 'currency' => 'SYP', 'merchant_name' => 'متجر إلكتروني (تجريبي)', 'merchant_category' => '5999',
        ]);
    }

    public function test_only_identity_checked_customers_get_a_card_and_only_its_last_four_digits_are_kept(): void
    {
        $level1 = $this->withPin($this->customerWithWallet());
        $this->postJson('/api/v1/cards', ['pin' => '246810'], $this->asUser($level1))
            ->assertForbidden()->assertJsonPath('error.code', 'kyc_level_2_required');

        $card = $this->card();
        $this->getJson('/api/v1/cards', $this->asUser($card->user))
            ->assertOk()
            ->assertJsonPath('data.0.masked', '•••• •••• •••• '.$card->last4)
            ->assertJsonMissingPath('data.0.issuer_token');
        $columns = DB::getSchemaBuilder()->getColumnListing('cards');
        $this->assertNotContains('pan', $columns);
        $this->assertNotContains('cvv', $columns);
    }

    public function test_an_approved_purchase_debits_the_wallet_once_even_if_the_issuer_retries(): void
    {
        $card = $this->card(10_000_000);

        $this->buy($card, 2_500_000, 'auth_1')->assertOk()->assertJsonPath('data.approved', true);
        $this->buy($card, 2_500_000, 'auth_1')->assertOk()->assertJsonPath('data.approved', true); // retry
        $this->assertSame(7_500_000, $card->wallet->fresh()->balance_minor);
        $this->assertSame(2_500_000, $this->system('SYS-CARD-SETTLEMENT')->balance_minor);

        $this->getJson("/api/v1/cards/{$card->id}/transactions", $this->asUser($card->user))
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'approved');
        $this->getJson('/api/v1/wallet/transactions', $this->asUser($card->user))
            ->assertJsonPath('data.0.counterparty.name', 'متجر إلكتروني (تجريبي)');

        // The merchant cancelled: money back, once.
        $this->issuer('authorization.reversal', ['authorization_id' => 'auth_1'])->assertJsonPath('data.status', 'reversed');
        $this->issuer('authorization.reversal', ['authorization_id' => 'auth_1'])->assertJsonPath('data.status', 'reversed');
        $this->assertSame(10_000_000, $card->wallet->fresh()->balance_minor);
        $this->assertTrue(app(LedgerVerifier::class)->run()['ok']);
    }

    public function test_declines_balance_card_limit_frozen_card_and_frozen_wallet(): void
    {
        $card = $this->card(60_000_000);
        $h = $this->asUser($card->user);

        $this->buy($card, 70_000_000)->assertJsonPath('data.approved', false)->assertJsonPath('data.decline_code', 'insufficient_funds');
        $this->buy($card, 40_000_000)->assertJsonPath('data.approved', true);
        $this->buy($card, 15_000_000)->assertJsonPath('data.decline_code', 'card_daily_limit'); // 500,000 SYP a day on the card

        $this->postJson("/api/v1/cards/{$card->id}/status", ['action' => 'freeze'], $h)->assertOk()->assertJsonPath('data.status', 'frozen');
        $this->buy($card, 1_000_000)->assertJsonPath('data.decline_code', 'card_inactive');
        $this->postJson("/api/v1/cards/{$card->id}/status", ['action' => 'unfreeze'], $h)->assertOk();

        $card->wallet->forceFill(['status' => 'frozen'])->save();
        $this->buy($card, 1_000_000)->assertJsonPath('data.decline_code', 'account_frozen');

        $this->assertSame(20_000_000, $card->wallet->fresh()->balance_minor);
        $this->getJson("/api/v1/cards/{$card->id}/transactions", $h)
            ->assertJsonPath('data.0.decline_reason', 'المحفظة مجمّدة');
    }

    public function test_unsigned_or_forged_issuer_requests_are_refused(): void
    {
        $card = $this->card();

        $this->postJson('/api/v1/card-issuer/events', ['type' => 'authorization.request', 'data' => []])->assertStatus(401);
        $this->issuer('authorization.request', ['authorization_id' => 'x', 'card_token' => $card->issuer_token, 'amount_minor' => 100, 'currency' => 'SYP', 'merchant_name' => 'x'], 'wrong_secret')
            ->assertStatus(401);
        $this->assertSame(10_000_000, $card->wallet->fresh()->balance_minor);
    }

    public function test_staff_see_a_customers_cards_and_compliance_can_freeze_one(): void
    {
        $card = $this->card();
        $this->buy($card, 1_000_000);

        $this->getJson("/api/v1/admin/cards?user_id={$card->user_id}", $this->asUser($this->userWithRole(RoleName::Support)))
            ->assertOk()->assertJsonPath('data.0.last4', $card->last4)->assertJsonCount(1, 'data.0.transactions');
        $this->postJson("/api/v1/admin/cards/{$card->id}/status", ['action' => 'freeze'], $this->asUser($this->userWithRole(RoleName::Support)))->assertForbidden();
        $this->postJson("/api/v1/admin/cards/{$card->id}/status", ['action' => 'freeze'], $this->asUser($this->userWithRole(RoleName::Compliance)))
            ->assertOk()->assertJsonPath('data.status', 'frozen');
        $this->assertDatabaseHas('audit_logs', ['action' => 'card.freeze']);
    }
}
