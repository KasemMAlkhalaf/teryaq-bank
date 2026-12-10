<?php

namespace Tests\Feature\Ledger;

use App\Modules\Identity\Enums\RoleName;
use App\Modules\Ledger\Models\LedgerRequest;
use App\Modules\Ledger\Services\LedgerVerifier;
use App\Shared\Audit\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LedgerRequestTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_reversal_request_undoes_an_entry_only_after_a_second_approval(): void
    {
        $customer = $this->customerWithWallet();
        $deposit = $this->deposit($customer->wallet, 700_000);
        [$a, $b] = [$this->userWithRole(RoleName::Finance), $this->userWithRole(RoleName::Admin)];

        $id = $this->postJson('/api/v1/admin/ledger/requests', ['type' => 'reversal', 'payload' => ['reference' => strtolower($deposit->reference)], 'reason' => 'إيداع مكرر'], $this->asUser($a))
            ->assertCreated()->assertJsonPath('data.amount_minor', 700_000)->json('data.id');
        $this->postJson("/api/v1/admin/ledger/requests/$id/approve", [], $this->asUser($b))->assertOk();

        $this->assertSame(0, $customer->wallet->fresh()->balance_minor);
        $this->assertDatabaseHas('journal_entries', ['reverses_entry_id' => $deposit->id]);
        $this->postJson('/api/v1/admin/ledger/requests', ['type' => 'reversal', 'payload' => ['reference' => $deposit->reference], 'reason' => 'مرة ثانية'], $this->asUser($a))
            ->assertStatus(422);
    }

    public function test_an_adjustment_that_would_overdraw_is_recorded_as_failed(): void
    {
        $customer = $this->customerWithWallet(1_000);
        [$a, $b] = [$this->userWithRole(RoleName::Finance), $this->userWithRole(RoleName::Finance)];

        $id = $this->postJson('/api/v1/admin/ledger/requests', [
            'type' => 'adjustment',
            'payload' => ['debit_account' => $customer->wallet->number, 'credit_account' => 'SYS-SUSPENSE', 'amount_minor' => 5_000],
            'reason' => 'استرجاع مبلغ أُضيف خطأ',
        ], $this->asUser($a))->assertCreated()->json('data.id');

        $this->postJson("/api/v1/admin/ledger/requests/$id/approve", [], $this->asUser($b))
            ->assertStatus(422)->assertJsonPath('error.code', 'insufficient_funds');
        $this->assertSame('failed', LedgerRequest::find($id)->status);
        $this->assertSame(1_000, $customer->wallet->fresh()->balance_minor);
        $this->assertTrue(app(LedgerVerifier::class)->run()['ok']);
    }

    public function test_rejection_needs_a_note_and_the_database_refuses_self_approval(): void
    {
        $customer = $this->customerWithWallet(1_000);
        [$a, $b] = [$this->userWithRole(RoleName::Finance), $this->userWithRole(RoleName::Finance)];
        $id = $this->postJson('/api/v1/admin/ledger/requests', [
            'type' => 'adjustment',
            'payload' => ['debit_account' => 'SYS-SUSPENSE', 'credit_account' => $customer->wallet->number, 'amount_minor' => 500],
            'reason' => 'تعويض عميل',
        ], $this->asUser($a))->json('data.id');

        $this->postJson("/api/v1/admin/ledger/requests/$id/reject", [], $this->asUser($b))->assertStatus(422);
        $this->postJson("/api/v1/admin/ledger/requests/$id/reject", ['note' => 'لا يوجد مستند'], $this->asUser($b))
            ->assertOk()->assertJsonPath('data.status', 'rejected');

        $this->assertDatabaseRejects(fn () => DB::table('ledger_requests')->where('id', $id)->update(['reviewed_by' => $a->id]));
        $this->assertSame(['ledger.request_created', 'ledger.request_rejected'], AuditLog::where('subject_type', 'ledger_request')->orderBy('id')->pluck('action')->all());
    }
}
