<?php

namespace App\Modules\Aml;

use App\Modules\Aml\Models\AmlAlert;
use App\Modules\Identity\Models\User;
use App\Modules\Ledger\Models\JournalEntry;
use App\Modules\Ledger\Models\LedgerAccount;
use Illuminate\Support\Facades\DB;

/**
 * The first anti-money-laundering rules (config bank.aml). Runs inside the
 * posting transaction, right after a movement, and only raises alerts for
 * compliance; it never blocks or reverses a payment (limits do the blocking).
 *
 * The same rule fires at most once per customer per window, so a burst of
 * activity is one alert to review, not fifty.
 */
class AmlMonitor
{
    /** [direction]: 'out' when money left [wallet], 'in' when it arrived. */
    public function check(User $user, LedgerAccount $wallet, JournalEntry $entry, int $amount, string $direction): void
    {
        $cfg = config('bank.aml');

        if ($amount >= $cfg['large_minor']) {
            $this->raise($user, $entry, 'large_transaction', 'high', ['amount_minor' => $amount, 'direction' => $direction], null);
        }

        if ($wallet->created_at !== null && $wallet->created_at->gt(now()->subDays($cfg['new_account_days'])) && $amount >= $cfg['new_account_minor']) {
            $this->raise($user, $entry, 'new_account', 'medium', [
                'amount_minor' => $amount, 'direction' => $direction, 'account_opened_at' => $wallet->created_at->toIso8601String(),
            ], now()->subDay());
        }

        if ($direction !== 'out') {
            return;
        }

        $floor = intdiv($cfg['large_minor'] * $cfg['structuring_floor_bp'], 10_000);
        $nearLarge = $this->outgoing($wallet, now()->subDay())
            ->filter(fn ($a) => $a >= $floor && $a < $cfg['large_minor']);
        if ($nearLarge->count() >= $cfg['structuring_count']) {
            $this->raise($user, $entry, 'structuring', 'high', [
                'count_24h' => $nearLarge->count(), 'total_minor' => $nearLarge->sum(), 'floor_minor' => $floor,
            ], now()->subDay());
        }

        $lastHour = $this->outgoing($wallet, now()->subHour());
        if ($lastHour->count() >= $cfg['velocity_count']) {
            $this->raise($user, $entry, 'velocity', 'medium', [
                'count_1h' => $lastHour->count(), 'total_minor' => $lastHour->sum(),
            ], now()->subHour());
        }
    }

    /** Amounts that left [wallet] since [since] (reversals excluded). */
    private function outgoing(LedgerAccount $wallet, $since)
    {
        return collect(DB::select(<<<'SQL'
            SELECT l.amount_minor FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id
            WHERE l.account_id = ? AND l.direction = 'debit' AND e.type <> 'reversal' AND e.posted_at >= ?
            SQL, [$wallet->id, $since]))->map(fn ($r) => (int) $r->amount_minor);
    }

    /** @param array<string, mixed> $details */
    private function raise(User $user, JournalEntry $entry, string $rule, string $severity, array $details, $dedupeSince): void
    {
        if ($dedupeSince !== null && AmlAlert::where('user_id', $user->id)->where('rule', $rule)->where('created_at', '>=', $dedupeSince)->exists()) {
            return;
        }
        (new AmlAlert)->forceFill([
            'user_id' => $user->id,
            'entry_id' => $entry->id,
            'rule' => $rule,
            'severity' => $severity,
            'details' => $details + ['reference' => $entry->reference],
            'status' => 'open',
        ])->save();
    }
}
