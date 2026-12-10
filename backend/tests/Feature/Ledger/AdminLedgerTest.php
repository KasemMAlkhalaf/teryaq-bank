<?php

namespace Tests\Feature\Ledger;

use App\Modules\Identity\Enums\RoleName;
use App\Shared\Audit\AuditLog;
use App\Shared\Exceptions\DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminLedgerTest extends TestCase
{
    use RefreshDatabase;

    public function test_customers_can_not_read_the_books(): void
    {
        $customer = $this->customerWithWallet(1_000);

        $this->getJson('/api/v1/admin/ledger/accounts', $this->asUser($customer))->assertForbidden();
        $this->getJson("/api/v1/admin/ledger/accounts/{$customer->wallet->id}", $this->asUser($customer))->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/admin/ledger/verify')->assertUnauthorized();
    }

    public function test_staff_search_accounts_by_number_phone_or_name(): void
    {
        $sara = $this->customerWithWallet(1_000, ['name' => 'سارة', 'phone' => '+963933123456']);
        $this->customerWithWallet(2_000, ['name' => 'خالد']);
        $headers = $this->asUser($this->userWithRole(RoleName::Support));

        $this->getJson('/api/v1/admin/ledger/accounts', $headers)
            ->assertOk()
            ->assertJsonPath('meta.total', 8) // 6 bank accounts first, then 2 wallets
            ->assertJsonPath('data.0.type', 'system');
        $this->getJson('/api/v1/admin/ledger/accounts?search=0933 123 456', $headers)->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.owner.name', 'سارة');
        $this->getJson('/api/v1/admin/ledger/accounts?search='.substr($sara->wallet->number, 0, 12), $headers)->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/admin/ledger/accounts?search=خالد', $headers)->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/admin/ledger/accounts?type=customer_wallet', $headers)->assertJsonPath('meta.total', 2);
    }

    public function test_opening_a_customer_account_is_audited_and_shows_its_statement_and_entries(): void
    {
        $customer = $this->customerWithWallet();
        $entry = $this->deposit($customer->wallet, 4_000);
        $support = $this->userWithRole(RoleName::Support);
        $headers = $this->asUser($support);

        $this->getJson("/api/v1/admin/ledger/accounts/{$customer->wallet->id}", $headers)
            ->assertOk()
            ->assertJsonPath('data.balance_minor', 4_000)
            ->assertJsonPath('data.owner.phone', $customer->phone);
        $this->assertTrue(AuditLog::where('action', 'account.viewed')->where('actor_id', $support->id)->exists());

        $this->getJson("/api/v1/admin/ledger/accounts/{$customer->wallet->id}/lines", $headers)
            ->assertOk()->assertJsonPath('data.0.reference', $entry->reference);
        $this->getJson('/api/v1/admin/ledger/entries/'.strtolower($entry->reference), $headers)
            ->assertOk()
            ->assertJsonPath('data.type', 'deposit')
            ->assertJsonCount(2, 'data.lines')
            ->assertJsonPath('data.lines.0.account', 'SYS-SETTLEMENT');
        $this->getJson('/api/v1/admin/ledger/verify', $headers)->assertOk()->assertJsonPath('data.ok', true);
    }

    public function test_compliance_freezes_and_unfreezes_with_a_reason_and_support_can_not(): void
    {
        $customer = $this->customerWithWallet(1_000);
        $wallet = $customer->wallet;

        $this->postJson("/api/v1/admin/ledger/accounts/{$wallet->id}/freeze", ['reason' => 'نشاط مشبوه قيد المراجعة'], $this->asUser($this->userWithRole(RoleName::Support)))
            ->assertForbidden();

        $compliance = $this->userWithRole(RoleName::Compliance);
        $headers = $this->asUser($compliance);
        $this->postJson("/api/v1/admin/ledger/accounts/{$wallet->id}/freeze", [], $headers)->assertStatus(422);
        $this->postJson("/api/v1/admin/ledger/accounts/{$wallet->id}/freeze", ['reason' => 'نشاط مشبوه قيد المراجعة'], $headers)
            ->assertOk()->assertJsonPath('data.status', 'frozen');

        // The customer sees it, and no money moves in or out.
        $this->getJson('/api/v1/wallet', $this->asUser($customer))->assertJsonPath('data.status', 'frozen');
        try {
            $this->deposit($wallet->fresh(), 500);
            $this->fail('Deposit into a frozen wallet.');
        } catch (DomainException $e) {
            $this->assertSame('account_frozen', $e->errorCode);
        }

        $headers = $this->asUser($compliance);
        $this->postJson("/api/v1/admin/ledger/accounts/{$wallet->id}/unfreeze", [], $headers)->assertOk()->assertJsonPath('data.status', 'active');
        $this->assertSame(
            ['account.frozen', 'account.unfrozen'],
            AuditLog::whereIn('action', ['account.frozen', 'account.unfrozen'])->orderBy('id')->pluck('action')->all(),
        );

        $settlement = $this->system('SYS-SETTLEMENT');
        $this->postJson("/api/v1/admin/ledger/accounts/{$settlement->id}/freeze", ['reason' => 'لا يجوز أبداً'], $headers)
            ->assertStatus(409)->assertJsonPath('error.code', 'system_account');
    }
}
