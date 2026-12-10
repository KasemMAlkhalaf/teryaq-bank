<?php

namespace Tests\Feature;

use App\Modules\Identity\Models\User;
use App\Modules\Ledger\Models\JournalEntry;
use App\Modules\Ledger\Services\LedgerVerifier;
use Database\Seeders\DemoBankSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DemoDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_demo_bank_is_fictional_balanced_and_safe_to_seed_twice(): void
    {
        Storage::fake('local'); // the demo KYC pictures
        $this->seed(DemoBankSeeder::class);
        $snapshot = [User::count(), JournalEntry::count()];
        $this->seed(DemoBankSeeder::class);
        $this->assertSame($snapshot, [User::count(), JournalEntry::count()]);

        // Fictional people, all on the 0999 test range, labelled تجريبي.
        foreach (User::all() as $user) {
            $this->assertStringStartsWith('+963999', $user->phone);
            $this->assertStringContainsString('تجريبي', $user->name);
        }

        $rami = User::where('phone', '+963999000011')->first();
        // Duplicate reversed, + Lina's transfer, − the electricity bill (now owed to the biller).
        $this->assertSame(77_500_000 - $this->system('SYS-BILLERS-PAYABLE')->balance_minor, $rami->wallet->balance_minor);
        $this->assertDatabaseHas('bill_payments', ['user_id' => $rami->id, 'status' => 'paid']);
        $this->assertTrue($rami->hasPin());
        $this->assertNull(User::where('phone', '+963999000014')->first()->wallet);
        $this->assertNull(User::where('phone', '+963999000002')->first()->wallet); // staff have none

        $this->assertTrue(app(LedgerVerifier::class)->run()['ok']);
        $this->assertSame(695_000_000, $this->system('SYS-SETTLEMENT')->balance_minor); // + agent float 5,000,000 SYP

        // The agent's float went through the two-person rule.
        $agent = User::where('phone', '+963999000021')->first();
        $this->assertSame(500_000_000, $agent->agentWallet->balance_minor);
        $this->assertDatabaseHas('ledger_requests', ['type' => 'agent_float', 'status' => 'approved']);
        $this->assertDatabaseHas('kyc_submissions', ['status' => 'pending']);
    }

    public function test_the_public_demo_seeds_the_fixed_partner_keys_so_a_reset_keeps_them_working(): void
    {
        Storage::fake('local');
        config([
            'bank.demo_partners.market.key' => 'tbk_demomarket0000001.market-secret-for-the-test',
            'bank.demo_partners.market.webhook_secret' => 'whsec_market_test',
            'bank.demo_partners.market.webhook_url' => 'http://market-api/api/v1/payments/teryaq-bank/webhook',
        ]);
        $this->seed(DemoBankSeeder::class);
        $this->seed(DemoBankSeeder::class); // a second run adds nothing

        $this->assertDatabaseCount('merchant_api_keys', 1);
        $this->getJson('/api/v1/merchant-api/payments', ['Authorization' => 'Bearer tbk_demomarket0000001.market-secret-for-the-test'])->assertOk();
        $this->getJson('/api/v1/merchant-api/payments', ['Authorization' => 'Bearer tbk_demomarket0000001.wrong'])->assertUnauthorized();
    }
}
