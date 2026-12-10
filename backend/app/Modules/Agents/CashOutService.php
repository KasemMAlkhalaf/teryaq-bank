<?php

namespace App\Modules\Agents;

use App\Modules\Agents\Models\CashOutRequest;
use App\Modules\Aml\AmlMonitor;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\PinService;
use App\Modules\Ledger\Enums\EntryType;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Posting;
use App\Modules\Ledger\Services\LedgerAccounts;
use App\Modules\Ledger\Services\LedgerService;
use App\Modules\Wallets\Fees;
use App\Modules\Wallets\Services\Limits;
use App\Shared\Audit\Audit;
use App\Shared\Exceptions\DomainException;
use App\Shared\Support\SyrianPhone;
use Illuminate\Support\Facades\DB;

/**
 * Cash withdrawals at an agent.
 *
 * 1. The customer asks (with the PIN): amount + fee move from the wallet to
 *    SYS-CASHOUT-HOLD, and a 6-digit code is shown in the app.
 * 2. At any agent the customer gives their phone number and the code; the
 *    agent enters them with the amount (and their own PIN). The held money
 *    goes to the agent's float and the fee to the bank; the agent pays cash.
 * 3. Unused codes expire after 30 minutes (or are cancelled): the hold is
 *    reversed and the money is back in the wallet.
 *
 * Five wrong codes for one customer cancel their open withdrawals.
 */
class CashOutService
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly LedgerAccounts $accounts,
        private readonly Limits $limits,
        private readonly PinService $pins,
        private readonly AmlMonitor $aml,
        private readonly Audit $audit,
    ) {}

    public function request(User $user, int $amount, string $pin, string $idempotencyKey): CashOutRequest
    {
        if ($existing = CashOutRequest::where('user_id', $user->id)->where('idempotency_key', $idempotencyKey)->first()) {
            if ($existing->amount_minor !== $amount) {
                throw new DomainException('idempotency_conflict', 'استُخدم مفتاح العملية نفسه لعملية مختلفة.', 409);
            }

            return $existing;
        }

        Limits::assertMinimum($amount);
        $wallet = $user->wallet ?? throw new DomainException('wallet_not_found', 'لا توجد محفظة لهذا الحساب بعد.', 404);
        $this->pins->verify($user, $pin);
        $fee = Fees::for('cash_out', $amount);

        return DB::transaction(function () use ($user, $wallet, $amount, $fee, $idempotencyKey) {
            $from = LedgerAccount::whereKey($wallet->id)->lockForUpdate()->first();
            $this->limits->assertCanSend($user->fresh(), $from, $amount + $fee);
            if ($from->balance_minor < $amount + $fee) {
                throw new DomainException('insufficient_funds', 'الرصيد غير كافٍ للمبلغ مع رسوم السحب.', 422, ['fee_minor' => $fee]);
            }

            $hold = $this->ledger->post(
                EntryType::Withdrawal,
                'سحب نقدي لدى وكيل',
                [Posting::debit($from, $amount + $fee), Posting::credit($this->accounts->system('SYS-CASHOUT-HOLD'), $amount + $fee)],
                "cashout-hold:u{$user->id}:{$idempotencyKey}",
                $user,
                ['channel' => 'agent', 'fee_minor' => $fee, 'stage' => 'hold'],
            );

            $request = new CashOutRequest;
            $request->forceFill([
                'user_id' => $user->id,
                'wallet_id' => $from->id,
                'amount_minor' => $amount,
                'fee_minor' => $fee,
                'code' => str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT),
                'attempts' => 0,
                'status' => 'pending',
                'idempotency_key' => $idempotencyKey,
                'hold_entry_id' => $hold->id,
                'expires_at' => now()->addMinutes((int) config('bank.cash_out.code_ttl_minutes')),
            ])->save();

            $this->aml->check($user, $from, $hold, $amount, 'out');

            return $request;
        });
    }

    public function cancel(User $user, CashOutRequest $request): CashOutRequest
    {
        if ($request->user_id !== $user->id) {
            throw new DomainException('not_found', 'العنصر المطلوب غير موجود.', 404);
        }

        return $this->release($request, 'cancelled', 'ألغاه العميل');
    }

    /** Releases every pending withdrawal past its time. Returns how many. */
    public function expireOverdue(): int
    {
        $count = 0;
        CashOutRequest::where('status', 'pending')->where('expires_at', '<=', now())->orderBy('id')
            ->each(function (CashOutRequest $r) use (&$count) {
                try {
                    $this->release($r, 'expired', 'انتهت صلاحية رمز السحب');
                    $count++;
                } catch (DomainException $e) {
                    // E.g. the wallet was frozen meanwhile: leave it for staff,
                    // keep releasing the others.
                    report($e);
                }
            });

        return $count;
    }

    /** The agent pays out: checks phone + code + amount, then settles. */
    public function complete(User $agent, LedgerAccount $float, string $phone, string $code, int $amount, string $pin, string $idempotencyKey): CashOutRequest
    {
        $key = "cashout-settle:a{$agent->id}:{$idempotencyKey}";
        if ($done = CashOutRequest::whereHas('settleEntry', fn ($q) => $q->where('idempotency_key', $key))->first()) {
            return $done;
        }

        $customer = User::where('phone', SyrianPhone::normalize($phone) ?? '')->first();
        if ($customer === null) {
            throw new DomainException('code_invalid', 'رقم الهاتف أو رمز السحب أو المبلغ غير صحيح.', 422);
        }
        $this->pins->verify($agent, $pin);
        $code = SyrianPhone::westernDigits(trim($code));

        $result = DB::transaction(function () use ($agent, $float, $customer, $code, $amount, $key) {
            $open = CashOutRequest::where('user_id', $customer->id)->open()->orderBy('id')->lockForUpdate()->get();
            $match = $open->first(fn (CashOutRequest $r) => hash_equals($r->code, $code) && $r->amount_minor === $amount);

            if ($match === null) {
                // Count the miss on every open withdrawal of this customer;
                // too many cancels them (money back to the wallet).
                foreach ($open as $r) {
                    $r->forceFill(['attempts' => $r->attempts + 1])->save();
                    if ($r->attempts >= (int) config('bank.cash_out.max_code_attempts')) {
                        $this->release($r, 'cancelled', 'محاولات خاطئة كثيرة لرمز السحب');
                    }
                }

                return null;
            }

            $holdTotal = $match->amount_minor + $match->fee_minor;
            $postings = [
                Posting::debit($this->accounts->system('SYS-CASHOUT-HOLD'), $holdTotal),
                Posting::credit($float, $match->amount_minor),
            ];
            if ($match->fee_minor > 0) {
                $postings[] = Posting::credit($this->accounts->system('SYS-FEES'), $match->fee_minor);
            }
            $settle = $this->ledger->post(EntryType::Withdrawal, 'تسليم سحب نقدي لدى وكيل', $postings, $key, $agent, [
                'channel' => 'agent', 'stage' => 'settle', 'cash_out_id' => $match->id, 'fee_minor' => $match->fee_minor,
            ]);
            $match->forceFill([
                'status' => 'completed',
                'settle_entry_id' => $settle->id,
                'agent_account_id' => $float->id,
                'closed_at' => now(),
            ])->save();

            return $match;
        });

        if ($result === null) {
            // Thrown after commit so the attempt counts stick.
            throw new DomainException('code_invalid', 'رقم الهاتف أو رمز السحب أو المبلغ غير صحيح.', 422);
        }

        return $result;
    }

    private function release(CashOutRequest $request, string $status, string $reason): CashOutRequest
    {
        return DB::transaction(function () use ($request, $status, $reason) {
            $row = CashOutRequest::whereKey($request->id)->lockForUpdate()->first();
            if ($row->status !== 'pending') {
                throw new DomainException('cash_out_closed', 'طلب السحب لم يعد قائماً.', 409);
            }
            $this->ledger->reverse($row->holdEntry, $reason, idempotencyKey: "cashout-release:{$row->id}");
            $row->forceFill(['status' => $status, 'closed_at' => now()])->save();

            return $row;
        });
    }
}
