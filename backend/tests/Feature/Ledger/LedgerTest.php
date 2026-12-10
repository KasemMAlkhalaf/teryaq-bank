<?php

namespace Tests\Feature\Ledger;

use App\Modules\Ledger\Enums\EntryType;
use App\Modules\Ledger\Models\JournalEntry;
use App\Modules\Ledger\Posting;
use App\Modules\Ledger\Services\LedgerService;
use App\Modules\Ledger\Services\LedgerVerifier;
use App\Shared\Exceptions\DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

class LedgerTest extends TestCase
{
    use RefreshDatabase;

    private function ledger(): LedgerService
    {
        return app(LedgerService::class);
    }

    public function test_a_deposit_is_one_balanced_entry_and_moves_both_balances(): void
    {
        $wallet = $this->customerWithWallet()->wallet;

        $entry = $this->deposit($wallet, 50_000_000);

        $this->assertSame(EntryType::Deposit, $entry->type);
        $this->assertMatchesRegularExpression('/^TB\d{6}[2-9A-HJ-NP-Z]{8}$/', $entry->reference);
        $this->assertCount(2, $entry->lines);
        $this->assertSame(50_000_000, $wallet->fresh()->balance_minor);
        $this->assertSame(50_000_000, $this->system('SYS-SETTLEMENT')->balance_minor);
        $this->assertSame(50_000_000, $entry->lines->firstWhere('account_id', $wallet->id)->balance_after_minor);
        $this->assertTrue(app(LedgerVerifier::class)->run()['ok']);
    }

    public function test_a_wallet_can_not_go_below_zero(): void
    {
        $a = $this->customerWithWallet(10_000)->wallet;
        $b = $this->customerWithWallet()->wallet;

        try {
            $this->ledger()->post(EntryType::Transfer, 'x', [Posting::debit($a, 10_001), Posting::credit($b, 10_001)]);
            $this->fail('Overdraft accepted.');
        } catch (DomainException $e) {
            $this->assertSame('insufficient_funds', $e->errorCode);
        }
        $this->assertSame(10_000, $a->fresh()->balance_minor);
        $this->assertSame(0, JournalEntry::where('type', 'transfer')->count());

        $this->ledger()->post(EntryType::Transfer, 'x', [Posting::debit($a, 10_000), Posting::credit($b, 10_000)]);
        $this->assertSame(0, $a->fresh()->balance_minor);
        $this->assertSame(10_000, $b->fresh()->balance_minor);
    }

    public function test_unbalanced_or_malformed_postings_never_reach_the_database(): void
    {
        $wallet = $this->customerWithWallet()->wallet;
        $settlement = $this->system('SYS-SETTLEMENT');

        $cases = [
            [Posting::debit($settlement, 100), Posting::credit($wallet, 99)],
            [Posting::credit($wallet, 100)],
            [Posting::debit($settlement, 0), Posting::credit($wallet, 0)],
            [Posting::debit($wallet, 100), Posting::credit($wallet, 100)],
        ];
        foreach ($cases as $postings) {
            try {
                $this->ledger()->post(EntryType::Deposit, 'x', $postings);
                $this->fail('Malformed postings accepted.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_the_same_idempotency_key_replays_and_a_different_request_with_it_is_refused(): void
    {
        $wallet = $this->customerWithWallet()->wallet;

        $first = $this->deposit($wallet, 1_000, 'agent-77-receipt-1');
        $again = $this->deposit($wallet, 1_000, 'agent-77-receipt-1');

        $this->assertSame($first->id, $again->id);
        $this->assertSame(1_000, $wallet->fresh()->balance_minor);

        try {
            $this->deposit($wallet, 2_000, 'agent-77-receipt-1');
            $this->fail('A different request reused the key.');
        } catch (DomainException $e) {
            $this->assertSame('idempotency_conflict', $e->errorCode);
        }
        $this->assertSame(1, JournalEntry::count());
    }

    public function test_frozen_accounts_take_no_postings(): void
    {
        $wallet = $this->customerWithWallet()->wallet;
        $wallet->forceFill(['status' => 'frozen'])->save();

        try {
            $this->deposit($wallet, 1_000);
            $this->fail('Posted to a frozen account.');
        } catch (DomainException $e) {
            $this->assertSame('account_frozen', $e->errorCode);
        }
        $this->assertSame(0, $this->system('SYS-SETTLEMENT')->balance_minor);
    }

    public function test_a_reversal_is_a_new_opposite_entry_and_happens_once(): void
    {
        $wallet = $this->customerWithWallet()->wallet;
        $deposit = $this->deposit($wallet, 7_000);

        $reversal = $this->ledger()->reverse($deposit, 'إدخال مكرر');

        $this->assertSame(EntryType::Reversal, $reversal->type);
        $this->assertSame($deposit->id, $reversal->reverses_entry_id);
        $this->assertSame(0, $wallet->fresh()->balance_minor);
        $this->assertSame(0, $this->system('SYS-SETTLEMENT')->balance_minor);
        // The original is untouched.
        $this->assertSame(2, $deposit->fresh()->lines()->count());

        foreach ([[$deposit, 'already_reversed'], [$reversal, 'cannot_reverse_reversal']] as [$entry, $code]) {
            try {
                $this->ledger()->reverse($entry->fresh(), 'مرة أخرى');
                $this->fail('Reversed twice.');
            } catch (DomainException $e) {
                $this->assertSame($code, $e->errorCode);
            }
        }
        $this->assertDatabaseHas('audit_logs', ['action' => 'ledger.entry_reversed', 'subject_id' => $deposit->id]);
    }

    public function test_a_reversal_fails_if_the_money_was_already_spent(): void
    {
        $a = $this->customerWithWallet()->wallet;
        $b = $this->customerWithWallet()->wallet;
        $deposit = $this->deposit($a, 5_000);
        $this->ledger()->post(EntryType::Transfer, 'x', [Posting::debit($a, 5_000), Posting::credit($b, 5_000)]);

        $this->expectException(DomainException::class);
        $this->ledger()->reverse($deposit, 'متأخر');
    }

    public function test_the_database_itself_refuses_unbalanced_entries_edits_deletes_and_overdrafts(): void
    {
        $wallet = $this->customerWithWallet()->wallet;
        $entry = $this->deposit($wallet, 1_000);
        $settlement = $this->system('SYS-SETTLEMENT');

        // An entry whose lines don't balance, written behind the service's back.
        $this->assertDatabaseRejects(function () use ($wallet, $settlement) {
            $id = DB::table('journal_entries')->insertGetId(['reference' => 'TBRAW1', 'type' => 'adjustment', 'description' => 'raw', 'posted_at' => now()]);
            DB::table('journal_lines')->insert([
                ['entry_id' => $id, 'account_id' => $settlement->id, 'currency' => 'SYP', 'direction' => 'debit', 'amount_minor' => 500, 'balance_after_minor' => 0],
                ['entry_id' => $id, 'account_id' => $wallet->id, 'currency' => 'SYP', 'direction' => 'credit', 'amount_minor' => 400, 'balance_after_minor' => 0],
            ]);
            DB::statement('SET CONSTRAINTS journal_lines_balanced IMMEDIATE');
        });
        // A single-line entry.
        $this->assertDatabaseRejects(function () use ($wallet) {
            $id = DB::table('journal_entries')->insertGetId(['reference' => 'TBRAW2', 'type' => 'adjustment', 'description' => 'raw', 'posted_at' => now()]);
            DB::table('journal_lines')->insert(['entry_id' => $id, 'account_id' => $wallet->id, 'currency' => 'SYP', 'direction' => 'credit', 'amount_minor' => 400, 'balance_after_minor' => 0]);
            DB::statement('SET CONSTRAINTS journal_lines_balanced IMMEDIATE');
        });
        // History can't be rewritten.
        $this->assertDatabaseRejects(fn () => DB::table('journal_lines')->where('entry_id', $entry->id)->update(['amount_minor' => 1]));
        $this->assertDatabaseRejects(fn () => DB::table('journal_lines')->where('entry_id', $entry->id)->delete());
        $this->assertDatabaseRejects(fn () => DB::table('journal_entries')->where('id', $entry->id)->update(['description' => 'x']));
        $this->assertDatabaseRejects(fn () => DB::table('journal_entries')->where('id', $entry->id)->delete());
        // Negative or zero amounts, wrong currency for the account, overdraft.
        $this->assertDatabaseRejects(fn () => DB::table('journal_lines')->insert(['entry_id' => $entry->id, 'account_id' => $wallet->id, 'currency' => 'SYP', 'direction' => 'credit', 'amount_minor' => -5, 'balance_after_minor' => 0]));
        $this->assertDatabaseRejects(fn () => DB::table('journal_lines')->insert(['entry_id' => $entry->id, 'account_id' => $wallet->id, 'currency' => 'USD', 'direction' => 'credit', 'amount_minor' => 5, 'balance_after_minor' => 0]));
        $this->assertDatabaseRejects(fn () => DB::table('ledger_accounts')->where('id', $wallet->id)->update(['balance_minor' => -1]));
        // One wallet per customer.
        $this->assertDatabaseRejects(fn () => DB::table('ledger_accounts')->insert([
            'number' => '700000009999', 'type' => 'customer_wallet', 'owner_user_id' => $wallet->owner_user_id,
            'currency' => 'SYP', 'normal_side' => 'credit',
        ]));

        $this->assertTrue(app(LedgerVerifier::class)->run()['ok']);
    }

    public function test_the_verifier_catches_a_balance_changed_outside_the_ledger(): void
    {
        $wallet = $this->customerWithWallet(3_000)->wallet;
        $this->assertTrue(app(LedgerVerifier::class)->run()['ok']);

        DB::table('ledger_accounts')->where('id', $wallet->id)->update(['balance_minor' => 999_999]);

        $report = app(LedgerVerifier::class)->run();
        $this->assertFalse($report['ok']);
        $this->assertSame($wallet->number, $report['mismatched_accounts'][0]['number']);
        $this->assertSame(3_000, $report['mismatched_accounts'][0]['computed_minor']);
        $this->assertFalse($report['trial_balance'][0]['balanced']);
        $this->artisan('ledger:verify')->assertExitCode(1);
    }

    public function test_the_trial_balance_holds_after_many_movements(): void
    {
        $wallets = collect(range(1, 4))->map(fn () => $this->customerWithWallet(100_000)->wallet);
        foreach (range(1, 20) as $i) {
            $from = $wallets[$i % 4];
            $to = $wallets[($i + 1) % 4];
            $this->ledger()->post(EntryType::Transfer, "t$i", [Posting::debit($from->fresh(), 1_000 * $i), Posting::credit($to->fresh(), 1_000 * $i)]);
        }

        $report = app(LedgerVerifier::class)->run();
        $this->assertTrue($report['ok'], json_encode($report));
        $this->assertSame(400_000, $wallets->sum(fn ($w) => $w->fresh()->balance_minor));
        $this->assertSame(400_000, $report['trial_balance'][0]['debit_normal_minor']);
        $this->artisan('ledger:verify')->assertExitCode(0);
    }
}
