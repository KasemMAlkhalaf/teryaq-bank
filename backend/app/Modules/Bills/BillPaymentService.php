<?php

namespace App\Modules\Bills;

use App\Modules\Aml\AmlMonitor;
use App\Modules\Bills\Gateway\Bill;
use App\Modules\Bills\Gateway\BillerException;
use App\Modules\Bills\Gateway\BillerGateway;
use App\Modules\Bills\Gateway\BillerUnavailable;
use App\Modules\Bills\Models\BillPayment;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\PinService;
use App\Modules\Ledger\Enums\EntryType;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Posting;
use App\Modules\Ledger\Services\LedgerAccounts;
use App\Modules\Ledger\Services\LedgerService;
use App\Modules\Wallets\Fees;
use App\Modules\Wallets\Services\Limits;
use App\Shared\Exceptions\DomainException;
use App\Shared\Support\SyrianPhone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Paying bills (electricity, water, phone, mobile top-up).
 *
 * 1. Inquiry: the biller says what the account owes. Nothing moves.
 * 2. Payment (PIN + Idempotency-Key): one entry takes amount + fee from the
 *    wallet into SYS-BILLERS-PAYABLE (money the bank now owes the biller).
 *    Committed BEFORE the biller is called, so the money can't be spent twice.
 * 3. The biller is told. Paid → done. Refused → the entry is reversed and
 *    the customer has the money back at once. No answer → the payment stays
 *    "processing" and `bills:reconcile` asks the biller again later.
 *
 * Passing SYS-BILLERS-PAYABLE on to each biller is a ledger request
 * (two people), like any manual posting, until a settlement partner exists.
 */
class BillPaymentService
{
    public function __construct(
        private readonly BillerGateway $gateway,
        private readonly LedgerService $ledger,
        private readonly LedgerAccounts $accounts,
        private readonly Limits $limits,
        private readonly PinService $pins,
        private readonly AmlMonitor $aml,
    ) {}

    /** @return list<array<string, mixed>> */
    public static function billers(): array
    {
        return collect(config('bank.billers'))->map(fn ($b, $code) => [
            'code' => $code,
            'name' => $b['name_ar'],
            'category' => $b['category'],
            'account_label' => $b['account_label'],
            'partial' => (bool) $b['partial'],
        ])->values()->all();
    }

    public function inquire(string $biller, string $account): Bill
    {
        $account = $this->normaliseAccount($biller, $account);
        try {
            return $this->gateway->inquire($biller, $account);
        } catch (BillerException $e) {
            throw new DomainException($e->errorCode, $e->getMessage(), 422);
        } catch (BillerUnavailable) {
            throw new DomainException('biller_unavailable', 'الجهة لا تستجيب حالياً. حاول بعد قليل.', 503);
        }
    }

    public function pay(User $user, string $biller, string $account, int $amount, string $pin, string $idempotencyKey): BillPayment
    {
        if ($done = BillPayment::where('user_id', $user->id)->where('idempotency_key', $idempotencyKey)->first()) {
            if ($done->biller !== $biller || $done->amount_minor !== $amount) {
                throw new DomainException('idempotency_conflict', 'استُخدم مفتاح العملية نفسه لعملية مختلفة.', 409);
            }

            return $done;
        }

        $account = $this->normaliseAccount($biller, $account);
        // Ask again at payment time: the amount the customer saw must still be right.
        $bill = $this->inquire($biller, $account);
        $partial = (bool) config("bank.billers.$biller.partial");
        if (! $partial && $amount !== $bill->amountMinor) {
            throw new DomainException('amount_mismatch', 'المبلغ المستحق تغيّر. استعلم عن الفاتورة من جديد.', 409, ['due_minor' => $bill->amountMinor]);
        }
        Limits::assertMinimum($amount);
        $wallet = $user->wallet ?? throw new DomainException('wallet_not_found', 'لا توجد محفظة لهذا الحساب بعد.', 404);
        $this->pins->verify($user, $pin);
        $fee = Fees::for('bill', $amount);
        $reference = 'BP'.strtoupper(Str::random(10));

        $payment = DB::transaction(function () use ($user, $wallet, $biller, $account, $amount, $fee, $bill, $reference, $idempotencyKey) {
            $from = LedgerAccount::whereKey($wallet->id)->lockForUpdate()->first();
            if ($from->balance_minor < $amount + $fee) {
                throw new DomainException('insufficient_funds', 'الرصيد غير كافٍ.', 422);
            }
            $this->limits->assertCanSend($user->fresh(), $from, $amount + $fee);

            $name = (string) config("bank.billers.$biller.name_ar");
            $postings = [Posting::debit($from, $amount + $fee), Posting::credit($this->accounts->system('SYS-BILLERS-PAYABLE'), $amount)];
            if ($fee > 0) {
                $postings[] = Posting::credit($this->accounts->system('SYS-FEES'), $fee);
            }
            $entry = $this->ledger->post(EntryType::Payment, "دفع فاتورة: $name", $postings, "bill:u{$user->id}:{$idempotencyKey}", $user, [
                'bill' => $reference, 'biller' => $biller, 'account' => $account, 'fee_minor' => $fee,
                'counterparty' => ['to' => ['name' => $name, 'wallet' => $account]],
            ]);

            $payment = new BillPayment;
            $payment->forceFill([
                'reference' => $reference, 'user_id' => $user->id, 'wallet_id' => $from->id,
                'biller' => $biller, 'account' => $account, 'customer_name' => $bill->customerName,
                'amount_minor' => $amount, 'fee_minor' => $fee, 'status' => 'processing',
                'idempotency_key' => $idempotencyKey, 'entry_id' => $entry->id,
            ])->save();
            $this->aml->check($user, $from, $entry, $amount, 'out');

            return $payment;
        });

        return $this->notifyBiller($payment);
    }

    /** Tells the biller (outside any transaction: the money is already safely held). */
    public function notifyBiller(BillPayment $payment): BillPayment
    {
        try {
            $receipt = $this->gateway->pay($payment->biller, $payment->account, $payment->amount_minor, $payment->reference);
            $payment->forceFill(['status' => 'paid', 'biller_reference' => $receipt, 'completed_at' => now()])->save();
        } catch (BillerException $e) {
            $this->refund($payment, $e->getMessage());
        } catch (BillerUnavailable) {
            // Unknown outcome: never refund on a guess. bills:reconcile decides.
        }

        return $payment->fresh();
    }

    /** Payments still "processing": ask each biller what happened. */
    public function reconcile(int $olderThanMinutes = 2): array
    {
        $done = ['paid' => 0, 'refunded' => 0, 'unknown' => 0];
        BillPayment::where('status', 'processing')->where('created_at', '<', now()->subMinutes($olderThanMinutes))->orderBy('id')
            ->each(function (BillPayment $p) use (&$done) {
                $answer = $this->gateway->status($p->biller, $p->reference);
                if ($answer['status'] === 'paid') {
                    $p->forceFill(['status' => 'paid', 'biller_reference' => $answer['receipt'] ?? null, 'completed_at' => now()])->save();
                    $done['paid']++;
                } elseif ($answer['status'] === 'failed') {
                    $this->refund($p, 'لم تؤكد الجهة استلام الدفعة.');
                    $done['refunded']++;
                } else {
                    $done['unknown']++;
                }
            });

        return $done;
    }

    private function refund(BillPayment $payment, string $reason): void
    {
        DB::transaction(function () use ($payment, $reason) {
            $row = BillPayment::whereKey($payment->id)->lockForUpdate()->first();
            if ($row->status !== 'processing') {
                return;
            }
            $reversal = $this->ledger->reverse($row->entry, "لم تتم دفعة الفاتورة: $reason", idempotencyKey: "bill-refund:{$row->id}");
            $row->forceFill(['status' => 'refunded', 'failure_reason' => mb_substr($reason, 0, 255), 'refund_entry_id' => $reversal->id, 'completed_at' => now()])->save();
        });
    }

    private function normaliseAccount(string $biller, string $account): string
    {
        $config = config("bank.billers.$biller") ?? throw new DomainException('biller_unknown', 'هذه الجهة غير متاحة.', 404);
        $account = preg_replace('/[\s\-]/', '', SyrianPhone::westernDigits(trim($account)));
        if (! preg_match($config['pattern'], $account)) {
            throw new DomainException('account_invalid', "{$config['account_label']} غير صحيح.", 422);
        }

        return $account;
    }
}
