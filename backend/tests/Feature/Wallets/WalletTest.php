<?php

namespace Tests\Feature\Wallets;

use App\Modules\Identity\Enums\RoleName;
use App\Modules\Identity\Models\User;
use App\Modules\Ledger\Enums\EntryType;
use App\Modules\Ledger\Posting;
use App\Modules\Ledger\Services\LedgerAccounts;
use App\Modules\Ledger\Services\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WalletTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_wallet_shows_balance_number_level_and_limits(): void
    {
        $user = $this->customerWithWallet(25_000_000);

        $response = $this->getJson('/api/v1/wallet', $this->asUser($user))->assertOk();

        $number = $response->json('data.number');
        $this->assertTrue(LedgerAccounts::isValidWalletNumber($number));
        $response
            ->assertJsonPath('data.number_display', trim(chunk_split($number, 4, ' ')))
            ->assertJsonPath('data.balance_minor', 25_000_000)
            ->assertJsonPath('data.currency', 'SYP')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.kyc.level', 1)
            ->assertJsonPath('data.kyc.limits.daily_out_minor', config('bank.kyc.levels.1.daily_out_minor'))
            ->assertJsonPath('data.pin_set', false);
    }

    public function test_the_statement_lists_movements_newest_first_with_running_balance(): void
    {
        $user = $this->customerWithWallet();
        $other = $this->customerWithWallet();
        $this->deposit($user->wallet, 10_000);
        $this->deposit($user->wallet, 5_000);
        app(LedgerService::class)->post(EntryType::Transfer, 'تحويل اختبار', [Posting::debit($user->wallet, 3_000), Posting::credit($other->wallet, 3_000)]);

        $response = $this->getJson('/api/v1/wallet/transactions', $this->asUser($user))
            ->assertOk()
            ->assertJsonPath('meta.total', 3);

        $this->assertSame(['out', 'in', 'in'], array_column($response->json('data'), 'flow'));
        $this->assertSame([-3_000, 5_000, 10_000], array_column($response->json('data'), 'signed_amount_minor'));
        $this->assertSame([12_000, 15_000, 10_000], array_column($response->json('data'), 'balance_after_minor'));
        $this->assertSame('تحويل', $response->json('data.0.type_label'));

        $this->getJson('/api/v1/wallet/transactions?type=deposit', $this->asUser($user))->assertJsonPath('meta.total', 2);
        // The other customer sees only their own line.
        $this->getJson('/api/v1/wallet/transactions', $this->asUser($other))
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.flow', 'in');
    }

    public function test_no_wallet_before_the_number_is_confirmed(): void
    {
        $user = User::factory()->unverified()->create();
        $user->assignRole(RoleName::Customer);

        $this->getJson('/api/v1/wallet', $this->asUser($user))
            ->assertForbidden()
            ->assertJsonPath('error.code', 'phone_not_verified');
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/wallet')->assertUnauthorized();
    }

    public function test_staff_get_no_wallet_from_signing_in(): void
    {
        $staff = $this->userWithRole(RoleName::Compliance, ['phone_verified_at' => null, 'password' => 'secret123']);

        $headers = $this->signIn($staff, 'secret123');

        $this->getJson('/api/v1/wallet', $headers)->assertNotFound()->assertJsonPath('error.code', 'wallet_not_found');
    }

    public function test_opening_a_wallet_twice_returns_the_same_one(): void
    {
        $user = $this->customerWithWallet();
        $again = app(LedgerAccounts::class)->openWallet($user);

        $this->assertSame($user->wallet->id, $again->id);
    }
}
