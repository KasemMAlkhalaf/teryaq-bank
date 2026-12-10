<?php

namespace Tests\Feature\Aml;

use App\Modules\Aml\Models\AmlAlert;
use App\Modules\Identity\Enums\RoleName;
use App\Modules\Identity\Models\User;
use App\Modules\Transfers\TransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AmlTest extends TestCase
{
    use RefreshDatabase;

    private function send(User $from, User $to, int $amount): void
    {
        app(TransferService::class)->send($from->fresh(), $to->phone, $amount, null, '246810', (string) Str::uuid());
    }

    /** Level-2 customers whose accounts are older than the new-account window. */
    private function seasoned(int $balance): User
    {
        $user = $this->withPin($this->customerWithWallet($balance, ['kyc_level' => 2]));
        $user->wallet->forceFill(['created_at' => now()->subMonths(2)])->save();

        return $user;
    }

    public function test_a_large_transfer_raises_a_high_alert_and_payments_still_go_through(): void
    {
        $a = $this->seasoned(600_000_000);
        $b = $this->seasoned(0);

        $this->send($a, $b, 50_000_000);

        $alerts = AmlAlert::where('rule', 'large_transaction')->get();
        $this->assertCount(2, $alerts); // sender (out) and recipient (in)
        $this->assertSame('high', $alerts[0]->severity);
        $this->assertSame(50_000_000, $b->wallet->fresh()->balance_minor);
    }

    public function test_structuring_and_velocity_raise_one_alert_each_per_window(): void
    {
        $a = $this->seasoned(800_000_000);
        $b = $this->seasoned(0);

        foreach (range(1, 4) as $_) {
            $this->send($a, $b, 45_000_000); // 90% of the large threshold
        }
        $this->assertSame(1, AmlAlert::where('rule', 'structuring')->count());
        $this->assertSame(0, AmlAlert::where('rule', 'large_transaction')->count());

        $c = $this->seasoned(10_000_000);
        foreach (range(1, 12) as $_) {
            $this->send($c, $b, 100_000);
        }
        $this->assertSame(1, AmlAlert::where('rule', 'velocity')->where('user_id', $c->id)->count());
    }

    public function test_a_new_account_moving_a_lot_is_flagged(): void
    {
        $fresh = $this->withPin($this->customerWithWallet(30_000_000, ['kyc_level' => 2]));
        $b = $this->seasoned(0);

        $this->send($fresh, $b, 25_000_000);

        $this->assertSame(1, AmlAlert::where('rule', 'new_account')->where('user_id', $fresh->id)->count());
    }

    public function test_compliance_clears_or_escalates_with_a_note(): void
    {
        $a = $this->seasoned(600_000_000);
        $this->send($a, $this->seasoned(0), 50_000_000);
        $alert = AmlAlert::where('user_id', $a->id)->first();
        $compliance = $this->asUser($this->userWithRole(RoleName::Compliance));

        $this->getJson('/api/v1/admin/aml/alerts', $this->asUser($this->userWithRole(RoleName::Support)))->assertForbidden();
        $this->getJson('/api/v1/admin/aml/alerts', $compliance)
            ->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.rule_label', 'عملية كبيرة');

        $this->postJson("/api/v1/admin/aml/alerts/{$alert->id}/resolve", ['resolution' => 'escalated'], $compliance)->assertStatus(422);
        $this->postJson("/api/v1/admin/aml/alerts/{$alert->id}/resolve", ['resolution' => 'escalated', 'note' => 'مصدر الأموال غير واضح'], $compliance)
            ->assertOk()->assertJsonPath('data.status', 'escalated');
        $this->postJson("/api/v1/admin/aml/alerts/{$alert->id}/resolve", ['resolution' => 'cleared', 'note' => 'مرة ثانية'], $compliance)
            ->assertStatus(409);
        $this->assertDatabaseHas('audit_logs', ['action' => 'aml.alert_escalated', 'subject_id' => $alert->id]);
    }
}
