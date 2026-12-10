<?php

namespace Tests\Feature;

use App\Modules\Identity\Enums\RoleName;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminOverviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_role_sees_only_its_own_queues_and_customers_see_nothing(): void
    {
        $this->customerWithWallet(5_000_000);

        $this->getJson('/api/v1/admin/overview', $this->asUser($this->customerWithWallet()))->assertForbidden();

        $support = $this->getJson('/api/v1/admin/overview', $this->asUser($this->userWithRole(RoleName::Support)))->assertOk();
        $this->assertSame(['ledger_requests_pending', 'cash_outs_pending', 'bills_processing'], array_keys($support->json('data.queues')));
        $support->assertJsonPath('data.money.customer_wallets.balance_minor', 5_000_000)
            ->assertJsonPath('data.ledger.ok', true)
            ->assertJsonPath('data.customers.count', 2);

        $compliance = $this->getJson('/api/v1/admin/overview', $this->asUser($this->userWithRole(RoleName::Compliance)))->assertOk();
        $this->assertSame(['kyc_pending', 'aml_open', 'merchants_pending', 'ledger_requests_pending', 'cash_outs_pending', 'bills_processing'], array_keys($compliance->json('data.queues')));
        $this->assertSame('deposit', $compliance->json('data.money.today.0.type'));
        $this->assertCount(6, $compliance->json('data.money.system'));
    }
}
