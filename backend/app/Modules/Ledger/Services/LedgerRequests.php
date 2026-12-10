<?php

namespace App\Modules\Ledger\Services;

use App\Modules\Identity\Models\User;
use App\Modules\Ledger\Enums\AccountType;
use App\Modules\Ledger\Enums\EntryType;
use App\Modules\Ledger\Models\JournalEntry;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Models\LedgerRequest;
use App\Modules\Ledger\Posting;
use App\Shared\Audit\Audit;
use App\Shared\Exceptions\DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The two-person rule for postings staff make by hand (ADR-7). One person
 * asks, a different person approves, and only then does money move.
 *
 * - agent_float: an agent brought cash to the bank; their float grows by
 *   the same amount (debit SYS-SETTLEMENT, credit the agent wallet).
 * - adjustment: a correcting entry between two named accounts.
 * - reversal: undo a posted entry by its reference.
 *
 * The database refuses an approval by the requester too (CHECK constraint).
 */
class LedgerRequests
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly LedgerAccounts $accounts,
        private readonly Audit $audit,
    ) {}

    /** @param array<string, mixed> $payload */
    public function create(User $actor, string $type, array $payload, string $reason): LedgerRequest
    {
        [$amount, $clean] = match ($type) {
            'agent_float' => $this->checkFloat($payload),
            'adjustment' => $this->checkAdjustment($payload),
            'reversal' => $this->checkReversal($payload),
            default => throw ValidationException::withMessages(['type' => 'نوع الطلب غير معروف.']),
        };

        return DB::transaction(function () use ($actor, $type, $clean, $amount, $reason) {
            $request = new LedgerRequest;
            $request->forceFill([
                'type' => $type,
                'status' => 'pending',
                'payload' => $clean,
                'amount_minor' => $amount,
                'reason' => $reason,
                'requested_by' => $actor->id,
            ])->save();
            $this->audit->record('ledger.request_created', $request, ['type' => $type, 'amount_minor' => $amount], $actor);

            return $request;
        });
    }

    public function approve(User $actor, LedgerRequest $request, ?string $note): LedgerRequest
    {
        $this->assertReviewable($actor, $request);

        try {
            return DB::transaction(function () use ($actor, $request, $note) {
                $row = LedgerRequest::whereKey($request->id)->lockForUpdate()->first();
                if ($row->status !== 'pending') {
                    throw new DomainException('request_closed', 'هذا الطلب لم يعد بانتظار الاعتماد.', 409);
                }
                $entry = $this->execute($row, $actor);
                $row->forceFill([
                    'status' => 'approved', 'reviewed_by' => $actor->id, 'reviewed_at' => now(),
                    'review_note' => $note, 'entry_id' => $entry->id,
                ])->save();
                $this->audit->record('ledger.request_approved', $row, ['entry' => $entry->reference], $actor);

                return $row;
            });
        } catch (DomainException $e) {
            if (in_array($e->errorCode, ['request_closed'], true)) {
                throw $e;
            }
            // The posting itself was refused (insufficient funds, frozen
            // account…): record why, so the request doesn't sit pending.
            $request->forceFill([
                'status' => 'failed', 'reviewed_by' => $actor->id, 'reviewed_at' => now(),
                'review_note' => mb_substr($e->getMessage(), 0, 500),
            ])->save();
            $this->audit->record('ledger.request_failed', $request, ['error' => $e->errorCode], $actor);

            throw $e;
        }
    }

    public function reject(User $actor, LedgerRequest $request, string $note): LedgerRequest
    {
        $this->assertReviewable($actor, $request);
        $request->forceFill(['status' => 'rejected', 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_note' => $note])->save();
        $this->audit->record('ledger.request_rejected', $request, ['note' => $note], $actor);

        return $request;
    }

    private function assertReviewable(User $actor, LedgerRequest $request): void
    {
        if ($request->requested_by === $actor->id) {
            throw new DomainException('four_eyes', 'لا يمكنك اعتماد طلب قدّمته بنفسك؛ يلزم موظف آخر.', 403);
        }
        if ($request->status !== 'pending') {
            throw new DomainException('request_closed', 'هذا الطلب لم يعد بانتظار الاعتماد.', 409);
        }
    }

    private function execute(LedgerRequest $request, User $approver): JournalEntry
    {
        $p = $request->payload;
        $key = "ledger-request:{$request->id}";
        $meta = ['ledger_request_id' => $request->id, 'requested_by' => $request->requested_by, 'approved_by' => $approver->id];

        return match ($request->type) {
            'agent_float' => $this->ledger->post(
                EntryType::Deposit,
                'تمويل رصيد وكيل نقداً لدى البنك',
                [Posting::debit($this->accounts->system('SYS-SETTLEMENT'), $request->amount_minor), Posting::credit($this->account($p['account']), $request->amount_minor)],
                $key, $approver, $meta + ['bank_receipt' => $p['bank_receipt']],
            ),
            'adjustment' => $this->ledger->post(
                EntryType::Adjustment,
                'قيد تصحيح: '.$request->reason,
                [Posting::debit($this->account($p['debit_account']), $request->amount_minor), Posting::credit($this->account($p['credit_account']), $request->amount_minor)],
                $key, $approver, $meta,
            ),
            'reversal' => $this->ledger->reverse(
                JournalEntry::where('reference', $p['reference'])->firstOrFail(),
                $request->reason, $approver, $key,
            ),
        };
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function checkFloat(array $p): array
    {
        $account = $this->account((string) ($p['account'] ?? ''), 'account');
        if ($account->type !== AccountType::AgentWallet) {
            throw ValidationException::withMessages(['account' => 'الحساب ليس رصيد وكيل.']);
        }
        $amount = $this->amount($p);
        if (blank($p['bank_receipt'] ?? null)) {
            throw ValidationException::withMessages(['bank_receipt' => 'أدخل رقم إيصال الإيداع النقدي.']);
        }

        return [$amount, ['account' => $account->number, 'bank_receipt' => mb_substr((string) $p['bank_receipt'], 0, 60)]];
    }

    private function checkAdjustment(array $p): array
    {
        $debit = $this->account((string) ($p['debit_account'] ?? ''), 'debit_account');
        $credit = $this->account((string) ($p['credit_account'] ?? ''), 'credit_account');
        if ($debit->id === $credit->id) {
            throw ValidationException::withMessages(['credit_account' => 'اختر حسابين مختلفين.']);
        }
        if ($debit->currency !== $credit->currency) {
            throw ValidationException::withMessages(['credit_account' => 'الحسابان بعملتين مختلفتين.']);
        }

        return [$this->amount($p), ['debit_account' => $debit->number, 'credit_account' => $credit->number]];
    }

    private function checkReversal(array $p): array
    {
        $entry = JournalEntry::where('reference', strtoupper((string) ($p['reference'] ?? '')))->with('lines')->first();
        if ($entry === null) {
            throw ValidationException::withMessages(['reference' => 'لا توجد عملية بهذا المرجع.']);
        }
        if ($entry->type === EntryType::Reversal || $entry->reversedBy()->exists()) {
            throw ValidationException::withMessages(['reference' => 'هذه العملية عكس، أو عُكست مسبقاً.']);
        }
        $amount = (int) $entry->lines->where('direction.value', 'debit')->sum('amount_minor');

        return [$amount, ['reference' => $entry->reference]];
    }

    private function amount(array $p): int
    {
        $amount = filter_var($p['amount_minor'] ?? null, FILTER_VALIDATE_INT);
        if ($amount === false || $amount <= 0) {
            throw ValidationException::withMessages(['amount_minor' => 'أدخل مبلغاً صحيحاً.']);
        }

        return $amount;
    }

    private function account(string $number, string $field = 'account'): LedgerAccount
    {
        return LedgerAccount::where('number', preg_replace('/\s+/', '', $number))->first()
            ?? throw ValidationException::withMessages([$field => 'لا يوجد حساب بهذا الرقم.']);
    }
}
