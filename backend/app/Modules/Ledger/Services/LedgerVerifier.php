<?php

namespace App\Modules\Ledger\Services;

use Illuminate\Support\Facades\DB;

/**
 * Re-derives the books from the journal and compares (daily, and on demand
 * from the admin API). Anything it reports is a bug or tampering and must be
 * investigated; it never "fixes" anything by itself.
 *
 * Checks:
 * 1. every entry balances per currency and has at least two lines;
 * 2. each account's stored balance equals the sum of its lines;
 * 3. each account's last line carries that same balance;
 * 4. trial balance: debit-normal balances = credit-normal balances, per currency.
 */
class LedgerVerifier
{
    /** @return array<string, mixed> */
    public function run(): array
    {
        $unbalanced = DB::select(<<<'SQL'
            SELECT e.reference
            FROM journal_entries e
            LEFT JOIN journal_lines l ON l.entry_id = e.id
            GROUP BY e.id, e.reference
            HAVING count(l.id) < 2
                OR sum(CASE WHEN l.direction = 'debit' THEN l.amount_minor ELSE -l.amount_minor END) <> 0
            ORDER BY e.id
            LIMIT 100
            SQL);

        $mismatched = DB::select(<<<'SQL'
            SELECT a.number, a.balance_minor AS stored,
                   COALESCE(s.computed, 0) AS computed,
                   last_line.balance_after_minor AS last_line
            FROM ledger_accounts a
            LEFT JOIN (
                SELECT l.account_id,
                       sum(CASE WHEN l.direction = a2.normal_side THEN l.amount_minor ELSE -l.amount_minor END) AS computed
                FROM journal_lines l JOIN ledger_accounts a2 ON a2.id = l.account_id
                GROUP BY l.account_id
            ) s ON s.account_id = a.id
            LEFT JOIN LATERAL (
                SELECT balance_after_minor FROM journal_lines WHERE account_id = a.id ORDER BY id DESC LIMIT 1
            ) last_line ON true
            WHERE a.balance_minor <> COALESCE(s.computed, 0)
               OR (last_line.balance_after_minor IS NOT NULL AND last_line.balance_after_minor <> a.balance_minor)
            ORDER BY a.id
            LIMIT 100
            SQL);

        $trial = collect(DB::select(<<<'SQL'
            SELECT currency,
                   sum(CASE WHEN normal_side = 'debit' THEN balance_minor ELSE 0 END) AS debit_normal,
                   sum(CASE WHEN normal_side = 'credit' THEN balance_minor ELSE 0 END) AS credit_normal
            FROM ledger_accounts GROUP BY currency ORDER BY currency
            SQL))->map(fn ($r) => [
            'currency' => $r->currency,
            'debit_normal_minor' => (int) $r->debit_normal,
            'credit_normal_minor' => (int) $r->credit_normal,
            'balanced' => (int) $r->debit_normal === (int) $r->credit_normal,
        ])->values()->all();

        $ok = $unbalanced === [] && $mismatched === [] && collect($trial)->every(fn ($t) => $t['balanced']);

        return [
            'ok' => $ok,
            'checked_at' => now()->toIso8601String(),
            'accounts' => (int) DB::table('ledger_accounts')->count(),
            'entries' => (int) DB::table('journal_entries')->count(),
            'unbalanced_entries' => array_map(fn ($r) => $r->reference, $unbalanced),
            'mismatched_accounts' => array_map(fn ($r) => [
                'number' => $r->number,
                'stored_minor' => (int) $r->stored,
                'computed_minor' => (int) $r->computed,
                'last_line_minor' => $r->last_line === null ? null : (int) $r->last_line,
            ], $mismatched),
            'trial_balance' => $trial,
        ];
    }
}
