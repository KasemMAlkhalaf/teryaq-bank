<?php

namespace App\Modules\Transfers;

use App\Modules\Aml\AmlMonitor;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\PinService;
use App\Modules\Ledger\Enums\EntryType;
use App\Modules\Ledger\Models\JournalEntry;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Posting;
use App\Modules\Ledger\Services\LedgerAccounts;
use App\Modules\Ledger\Services\LedgerService;
use App\Modules\Wallets\Fees;
use App\Modules\Wallets\Services\Limits;
use App\Modules\Wallets\Services\RecipientResolver;
use App\Shared\Exceptions\DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Customer-to-customer transfers. One ledger entry: the sender is debited
 * amount + fee, the recipient credited the amount, the bank's fee account
 * the fee. Approved with the transaction PIN; retried safely with the
 * client's Idempotency-Key.
 */
class TransferService
{
    public function __construct(
        private readonly RecipientResolver $recipients,
        private readonly Limits $limits,
        private readonly PinService $pins,
        private readonly LedgerService $ledger,
        private readonly LedgerAccounts $accounts,
        private readonly AmlMonitor $aml,
    ) {}

    /** What the app shows before asking for the PIN. Nothing moves. */
    public function preview(User $sender, string $to, int $amount): array
    {
        Limits::assertMinimum($amount);
        $wallet = $this->senderWallet($sender);
        $recipient = $this->recipients->resolve($to);
        $this->assertNotSelf($wallet, $recipient);
        $fee = Fees::for('transfer', $amount);

        return [
            'recipient' => [
                'name' => RecipientResolver::maskName($recipient->owner->name),
                'wallet' => '•••• '.substr($recipient->number, -4),
            ],
            'amount_minor' => $amount,
            'fee_minor' => $fee,
            'total_minor' => $amount + $fee,
            'balance_after_minor' => $wallet->balance_minor - $amount - $fee,
            'remaining' => $this->limits->remaining($sender, $wallet),
        ];
    }

    public function send(User $sender, string $to, int $amount, ?string $note, string $pin, string $idempotencyKey): JournalEntry
    {
        $key = "transfer:u{$sender->id}:{$idempotencyKey}";
        Limits::assertMinimum($amount);
        $wallet = $this->senderWallet($sender);
        $recipient = $this->recipients->resolve($to);

        // A retry of a transfer that already went through: same answer, no
        // second PIN check (the first one passed). The key reused for a
        // different transfer is refused.
        if ($done = JournalEntry::where('idempotency_key', $key)->with('lines.account')->first()) {
            $same = $done->lines->contains(fn ($l) => $l->account_id === $recipient->id && $l->amount_minor === $amount && $l->direction->value === 'credit');
            if (! $same) {
                throw new DomainException('idempotency_conflict', 'استُخدم مفتاح العملية نفسه لعملية مختلفة.', 409);
            }

            return $done;
        }

        $this->assertNotSelf($wallet, $recipient);
        $this->pins->verify($sender, $pin);
        $fee = Fees::for('transfer', $amount);

        return DB::transaction(function () use ($sender, $wallet, $recipient, $amount, $fee, $note, $key) {
            // Lock both wallets (id order) before checking limits and balances.
            $locked = LedgerAccount::whereKey([$wallet->id, $recipient->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $from = $locked[$wallet->id]->setRelation('owner', $sender);
            $to = $locked[$recipient->id]->setRelation('owner', $recipient->owner);

            if ($from->balance_minor < $amount + $fee) {
                throw new DomainException('insufficient_funds', 'الرصيد غير كافٍ.', 422);
            }
            $this->limits->assertCanSend($sender->fresh(), $from, $amount + $fee);
            $this->limits->assertCanReceive($to, $amount);

            $postings = [Posting::debit($from, $amount + $fee), Posting::credit($to, $amount)];
            if ($fee > 0) {
                $postings[] = Posting::credit($this->accounts->system('SYS-FEES'), $fee);
            }
            $entry = $this->ledger->post(EntryType::Transfer, 'تحويل', $postings, $key, $sender, [
                'fee_minor' => $fee,
                'note' => $note !== null && $note !== '' ? mb_substr($note, 0, 140) : null,
                'counterparty' => [
                    'from' => ['name' => RecipientResolver::maskName($sender->name), 'wallet' => $from->number],
                    'to' => ['name' => RecipientResolver::maskName($to->owner->name), 'wallet' => $to->number],
                ],
            ]);

            $this->aml->check($sender, $from, $entry, $amount, 'out');
            $this->aml->check($to->owner, $to, $entry, $amount, 'in');

            return $entry;
        });
    }

    private function senderWallet(User $sender): LedgerAccount
    {
        return $sender->wallet ?? throw new DomainException('wallet_not_found', 'لا توجد محفظة لهذا الحساب بعد.', 404);
    }

    private function assertNotSelf(LedgerAccount $from, LedgerAccount $to): void
    {
        if ($from->id === $to->id) {
            throw new DomainException('self_transfer', 'لا يمكنك التحويل إلى محفظتك نفسها.', 422);
        }
    }
}
