<?php

namespace App\Modules\Ledger\Services;

use App\Modules\Identity\Models\User;
use App\Modules\Ledger\Enums\AccountStatus;
use App\Modules\Ledger\Enums\EntryType;
use App\Modules\Ledger\Models\JournalEntry;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Posting;
use App\Shared\Audit\Audit;
use App\Shared\Exceptions\DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The only way money moves (ADR-2). Every movement is one balanced journal
 * entry; balances are updated in the same transaction, under row locks.
 *
 * - Accounts are locked FOR UPDATE in id order, so two postings touching the
 *   same accounts never deadlock and never both spend the same money.
 * - An idempotency key makes retries safe: the same key with the same
 *   postings returns the first entry; with different postings it's refused.
 * - The database re-checks what matters (balanced entries, no overdraft,
 *   append-only), so a bug here can't corrupt the books silently.
 */
class LedgerService
{
    private const REFERENCE_ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    public function __construct(private readonly Audit $audit) {}

    /**
     * @param  array<int, Posting>  $postings
     * @param  array<string, mixed>  $metadata
     */
    public function post(
        EntryType $type,
        string $description,
        array $postings,
        ?string $idempotencyKey = null,
        ?User $by = null,
        array $metadata = [],
        ?JournalEntry $reverses = null,
    ): JournalEntry {
        $this->assertBalanced($postings);
        $hash = $this->requestHash($type, $postings);

        if ($idempotencyKey !== null && ($existing = $this->replay($idempotencyKey, $hash))) {
            return $existing;
        }

        return DB::transaction(function () use ($type, $description, $postings, $idempotencyKey, $by, $metadata, $reverses, $hash) {
            $ids = collect($postings)->map(fn (Posting $p) => $p->account->id)->unique()->sort()->values();
            $accounts = LedgerAccount::whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            // A concurrent request with the same key may have won while we waited.
            if ($idempotencyKey !== null && ($existing = $this->replay($idempotencyKey, $hash))) {
                return $existing;
            }

            $balances = [];
            foreach ($accounts as $account) {
                if ($account->status !== AccountStatus::Active) {
                    throw new DomainException(
                        $account->status === AccountStatus::Frozen ? 'account_frozen' : 'account_closed',
                        $account->status === AccountStatus::Frozen ? 'الحساب مجمّد ولا يقبل عمليات.' : 'الحساب مغلق.',
                        409,
                        ['account' => $account->number],
                    );
                }
                $balances[$account->id] = $account->balance_minor;
            }

            $lines = [];
            foreach ($postings as $posting) {
                $account = $accounts[$posting->account->id];
                $balances[$account->id] += $account->delta($posting->side, $posting->amount);
                $lines[] = [$account, $posting, $balances[$account->id]];
            }
            foreach ($accounts as $account) {
                if ($balances[$account->id] < 0 && ! $account->allow_negative) {
                    throw new DomainException('insufficient_funds', 'الرصيد غير كافٍ.', 422, ['account' => $account->number]);
                }
            }

            $entry = $this->insertEntry([
                'reference' => $this->newReference(),
                'type' => $type,
                'description' => mb_substr($description, 0, 255),
                'idempotency_key' => $idempotencyKey,
                'request_hash' => $hash,
                'reverses_entry_id' => $reverses?->id,
                'created_by' => $by?->id,
                'metadata' => $metadata === [] ? null : $metadata,
                'posted_at' => now(),
            ]);
            if ($entry === null) {
                // Lost an idempotency race on accounts we didn't share a lock on.
                return $this->replay($idempotencyKey, $hash);
            }

            foreach ($lines as [$account, $posting, $after]) {
                (new JournalLine)->forceFill([
                    'entry_id' => $entry->id,
                    'account_id' => $account->id,
                    'currency' => $account->currency,
                    'direction' => $posting->side,
                    'amount_minor' => $posting->amount,
                    'balance_after_minor' => $after,
                ])->save();
            }
            foreach ($accounts as $account) {
                if ($balances[$account->id] !== $account->balance_minor) {
                    LedgerAccount::whereKey($account->id)->update(['balance_minor' => $balances[$account->id], 'updated_at' => now()]);
                }
            }

            // Run the database's balance check now rather than at commit, so a
            // failure surfaces here (and inside test transactions too).
            DB::statement('SET CONSTRAINTS journal_lines_balanced IMMEDIATE');
            DB::statement('SET CONSTRAINTS journal_lines_balanced DEFERRED');

            return $entry->load('lines.account');
        });
    }

    /**
     * Undoes [entry] with a new, opposite entry. The original stays as it
     * was. Fails like any posting if the money has already been spent.
     */
    public function reverse(JournalEntry $entry, string $reason, ?User $by = null, ?string $idempotencyKey = null): JournalEntry
    {
        if ($entry->type === EntryType::Reversal) {
            throw new DomainException('cannot_reverse_reversal', 'لا يمكن عكس عملية عكس؛ أنشئ قيد تصحيح.', 409);
        }
        if ($entry->reversedBy()->exists()) {
            throw new DomainException('already_reversed', 'عُكست هذه العملية مسبقاً.', 409);
        }

        $postings = $entry->lines()->with('account')->get()
            ->map(fn (JournalLine $line) => new Posting($line->account, $line->direction->opposite(), $line->amount_minor))
            ->all();

        return DB::transaction(function () use ($entry, $reason, $by, $idempotencyKey, $postings) {
            $reversal = $this->post(
                EntryType::Reversal,
                "عكس العملية {$entry->reference}: {$reason}",
                $postings,
                $idempotencyKey,
                $by,
                ['reason' => $reason],
                $entry,
            );
            $this->audit->record('ledger.entry_reversed', $entry, ['reversal' => $reversal->reference, 'reason' => $reason], $by);

            return $reversal;
        });
    }

    /** @param array<int, Posting> $postings */
    private function assertBalanced(array $postings): void
    {
        if (count($postings) < 2) {
            throw new InvalidArgumentException('A journal entry needs at least two postings.');
        }
        $totals = [];
        $sides = [];
        foreach ($postings as $p) {
            if (! $p instanceof Posting || $p->amount <= 0) {
                throw new InvalidArgumentException('Postings must be Posting objects with a positive amount.');
            }
            $currency = $p->account->currency;
            $totals[$currency] = ($totals[$currency] ?? 0) + ($p->side->value === 'debit' ? $p->amount : -$p->amount);
            $sides[$p->account->id][$p->side->value] = true;
        }
        foreach ($totals as $currency => $total) {
            if ($total !== 0) {
                throw new InvalidArgumentException("Postings in {$currency} don't balance (difference {$total}).");
            }
        }
        foreach ($sides as $accountId => $s) {
            if (count($s) > 1) {
                throw new InvalidArgumentException("Account {$accountId} is both debited and credited in one entry.");
            }
        }
    }

    /** @param array<int, Posting> $postings */
    private function requestHash(EntryType $type, array $postings): string
    {
        $parts = array_map(fn (Posting $p) => [$p->account->id, $p->side->value, $p->amount], $postings);
        sort($parts);

        return hash('sha256', json_encode([$type->value, $parts]));
    }

    private function replay(string $key, string $hash): ?JournalEntry
    {
        $existing = JournalEntry::where('idempotency_key', $key)->first();
        if ($existing === null) {
            return null;
        }
        if (! hash_equals($existing->request_hash ?? '', $hash)) {
            throw new DomainException('idempotency_conflict', 'استُخدم مفتاح العملية نفسه لعملية مختلفة.', 409);
        }

        return $existing->load('lines.account');
    }

    /** Inserts in a savepoint; null if the idempotency key was taken meanwhile. */
    private function insertEntry(array $attributes): ?JournalEntry
    {
        try {
            return DB::transaction(function () use ($attributes) {
                $entry = new JournalEntry;
                $entry->forceFill($attributes)->save();

                return $entry;
            });
        } catch (UniqueConstraintViolationException $e) {
            if ($attributes['idempotency_key'] !== null && str_contains($e->getMessage(), 'idempotency_key')) {
                return null;
            }
            throw $e;
        }
    }

    /** "TB" + date + 8 unambiguous characters, e.g. TB261117K7Q2MX9A. */
    private function newReference(): string
    {
        $chars = '';
        for ($i = 0; $i < 8; $i++) {
            $chars .= self::REFERENCE_ALPHABET[random_int(0, strlen(self::REFERENCE_ALPHABET) - 1)];
        }

        return 'TB'.now()->format('ymd').$chars;
    }
}
