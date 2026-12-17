<?php

namespace App\Modules\Merchants\Services;

use App\Modules\Aml\AmlMonitor;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\PinService;
use App\Modules\Ledger\Enums\AccountStatus;
use App\Modules\Ledger\Enums\EntryType;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Posting;
use App\Modules\Ledger\Services\LedgerAccounts;
use App\Modules\Ledger\Services\LedgerService;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Merchants\Models\MerchantApiKey;
use App\Modules\Merchants\Models\PaymentIntent;
use App\Modules\Merchants\Models\PaymentMandate;
use App\Modules\Merchants\Models\PaymentRefund;
use App\Modules\Wallets\Services\Limits;
use App\Modules\Wallets\Services\RecipientResolver;
use App\Shared\Exceptions\DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Paying merchants.
 *
 * - A merchant's server creates a payment intent (amount, its own order
 *   reference); the customer's app opens it from a QR code or a link and
 *   pays with the PIN. A shop's printed QR lets the customer type the
 *   amount instead (the intent is created at payment time).
 *   The owner can also ask for an amount from the app (source `app`).
 * - Paying is one entry: the customer is debited the amount, the merchant
 *   credited amount − fee, the bank's fee account the fee. The customer
 *   pays no fee.
 * - Refunds (partial or full, never more than paid) return the amount to
 *   the customer; the matching share of the fee comes back from the bank.
 * - Every state change emits a signed webhook.
 */
class PaymentService
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly LedgerAccounts $accounts,
        private readonly Limits $limits,
        private readonly PinService $pins,
        private readonly AmlMonitor $aml,
        private readonly Webhooks $webhooks,
        private readonly MerchantService $merchants,
    ) {}

    /** @param array{amount_minor: int, reference?: ?string, description?: ?string, expires_in_minutes?: ?int, metadata?: ?array} $data */
    public function create(Merchant $merchant, ?MerchantApiKey $key, array $data, string $idempotencyKey, string $source = 'api'): PaymentIntent
    {
        $this->merchants->assertActive($merchant);
        if ($existing = PaymentIntent::where('merchant_id', $merchant->id)->where('idempotency_key', $idempotencyKey)->first()) {
            if ($existing->amount_minor !== (int) $data['amount_minor'] || $existing->merchant_reference !== ($data['reference'] ?? null)) {
                throw new DomainException('idempotency_conflict', 'استُخدم مفتاح العملية نفسه لطلب مختلف.', 409);
            }

            return $existing;
        }
        Limits::assertMinimum((int) $data['amount_minor']);
        $ttl = min((int) ($data['expires_in_minutes'] ?? config('bank.payments.default_ttl_minutes')), (int) config('bank.payments.max_ttl_minutes'));

        $intent = new PaymentIntent;
        $intent->forceFill([
            'id' => PaymentIntent::newId(),
            'merchant_id' => $merchant->id,
            'api_key_id' => $key?->id,
            'source' => $source,
            'amount_minor' => (int) $data['amount_minor'],
            'currency' => (string) config('bank.currency'),
            'status' => 'requires_payment',
            'merchant_reference' => $data['reference'] ?? null,
            'description' => $data['description'] ?? null,
            'idempotency_key' => $idempotencyKey,
            'metadata' => $data['metadata'] ?? null,
            'expires_at' => now()->addMinutes(max(1, $ttl)),
        ])->save();

        return $intent;
    }

    public function cancel(PaymentIntent $intent): PaymentIntent
    {
        return DB::transaction(function () use ($intent) {
            $row = PaymentIntent::whereKey($intent->id)->lockForUpdate()->first();
            if ($row->status !== 'requires_payment') {
                throw new DomainException('payment_not_cancellable', 'لا يمكن إلغاء طلب دفع مدفوع أو مغلق.', 409);
            }
            $row->forceFill(['status' => 'cancelled', 'closed_at' => now()])->save();
            $this->webhooks->emit($row->merchant, $row->api_key_id, 'payment.cancelled', $row->toApi());

            return $row;
        });
    }

    /** The customer pays an intent from a QR code or link. */
    public function pay(User $payer, PaymentIntent $intent, string $pin, string $idempotencyKey): PaymentIntent
    {
        $key = "payment:u{$payer->id}:{$idempotencyKey}";
        if ($intent->status === 'succeeded' && $intent->payer_user_id === $payer->id && $intent->entry?->idempotency_key === $key) {
            return $intent; // a retry of this very payment
        }
        $this->assertPayable($intent, $payer);
        $this->pins->verify($payer, $pin);

        return DB::transaction(fn () => $this->settle($payer, $intent->id, $key));
    }

    /** The customer scanned a shop's printed QR and typed the amount. */
    public function payMerchant(User $payer, Merchant $merchant, int $amount, ?string $note, string $pin, string $idempotencyKey): PaymentIntent
    {
        $scoped = "u{$payer->id}:{$idempotencyKey}";
        if ($existing = PaymentIntent::where('merchant_id', $merchant->id)->where('idempotency_key', $scoped)->first()) {
            if ($existing->amount_minor !== $amount) {
                throw new DomainException('idempotency_conflict', 'استُخدم مفتاح العملية نفسه لعملية مختلفة.', 409);
            }
            if ($existing->status === 'succeeded') {
                return $existing;
            }
        }
        $this->merchants->assertActive($merchant);
        Limits::assertMinimum($amount);
        $this->pins->verify($payer, $pin);

        return DB::transaction(function () use ($payer, $merchant, $amount, $note, $scoped, $existing) {
            $intent = $existing ?? (new PaymentIntent)->forceFill([
                'id' => PaymentIntent::newId(),
                'merchant_id' => $merchant->id,
                'source' => 'qr_static',
                'amount_minor' => $amount,
                'currency' => (string) config('bank.currency'),
                'status' => 'requires_payment',
                'description' => $note !== null && $note !== '' ? mb_substr($note, 0, 140) : null,
                'idempotency_key' => $scoped,
                'expires_at' => now()->addMinutes(5),
            ]);
            $intent->save();
            $this->assertPayable($intent->setRelation('merchant', $merchant), $payer);

            return $this->settle($payer, $intent->id, "payment:u{$payer->id}:{$scoped}");
        });
    }

    /**
     * An automatic payment. {@see MandateService::charge()} calls this inside its
     * transaction, with the mandate locked and its own rules already checked:
     * the PIN was given when the customer approved the mandate.
     */
    public function chargeMandate(PaymentMandate $mandate, ?MerchantApiKey $key, int $amount, ?string $reference, ?string $description, string $idempotencyKey): PaymentIntent
    {
        $intent = new PaymentIntent;
        $intent->forceFill([
            'id' => PaymentIntent::newId(),
            'merchant_id' => $mandate->merchant_id,
            'mandate_id' => $mandate->id,
            'api_key_id' => $key?->id ?? $mandate->api_key_id,
            'source' => 'mandate',
            'amount_minor' => $amount,
            'currency' => $mandate->currency,
            'status' => 'requires_payment',
            'merchant_reference' => $reference,
            'description' => $description,
            'idempotency_key' => $idempotencyKey,
            'expires_at' => now()->addMinutes(5),
        ])->save();

        return $this->settle($mandate->payer, $intent->id, "payment:{$intent->id}");
    }

    /** Partial or full refund to the payer; [actor] is the API key or the owner. */
    public function refund(PaymentIntent $intent, int $amount, string $reason, string $idempotencyKey): PaymentRefund
    {
        if ($done = PaymentRefund::where('intent_id', $intent->id)->where('idempotency_key', $idempotencyKey)->first()) {
            if ($done->amount_minor !== $amount) {
                throw new DomainException('idempotency_conflict', 'استُخدم مفتاح العملية نفسه لاسترداد مختلف.', 409);
            }

            return $done;
        }
        if ($amount <= 0) {
            throw new DomainException('amount_invalid', 'مبلغ الاسترداد غير صحيح.', 422);
        }

        return DB::transaction(function () use ($intent, $amount, $reason, $idempotencyKey) {
            $row = PaymentIntent::whereKey($intent->id)->lockForUpdate()->with(['merchant.wallet', 'payer.wallet'])->first();
            if ($row->status !== 'succeeded') {
                throw new DomainException('payment_not_refundable', 'لا يمكن استرداد طلب غير مدفوع.', 409);
            }
            $left = $row->amount_minor - $row->refunded_minor;
            if ($amount > $left) {
                throw new DomainException('refund_too_large', 'المبلغ أكبر من المتبقي القابل للاسترداد.', 422, ['refundable_minor' => $left]);
            }

            // The fee comes back in proportion; the last refund takes the remainder.
            $feeBack = (int) $row->refunds()->sum('fee_returned_minor');
            $feeShare = $amount === $left
                ? $row->fee_minor - $feeBack
                : intdiv($row->fee_minor * $amount, $row->amount_minor);

            $merchantWallet = $row->merchant->wallet;
            $payerWallet = $row->payer->wallet;
            $postings = [Posting::credit($payerWallet, $amount)];
            if ($amount - $feeShare > 0) {
                $postings[] = Posting::debit($merchantWallet, $amount - $feeShare);
            }
            if ($feeShare > 0) {
                $postings[] = Posting::debit($this->accounts->system('SYS-FEES'), $feeShare);
            }

            $id = PaymentIntent::newId('re_');
            try {
                $entry = $this->ledger->post(EntryType::Refund, 'استرداد من '.$row->merchant->name, $postings, "refund:{$row->id}:{$idempotencyKey}", null, [
                    'payment' => $row->id, 'refund' => $id, 'fee_minor' => 0,
                    'counterparty' => [
                        'from' => ['name' => $row->merchant->name, 'wallet' => $merchantWallet->number],
                        'to' => ['name' => RecipientResolver::maskName($row->payer->name), 'wallet' => $payerWallet->number],
                    ],
                ]);
            } catch (DomainException $e) {
                if ($e->errorCode === 'insufficient_funds') {
                    throw new DomainException('insufficient_funds', 'رصيد التاجر لا يكفي للاسترداد.', 422);
                }
                throw $e;
            }

            $refund = new PaymentRefund;
            $refund->forceFill([
                'id' => $id, 'intent_id' => $row->id, 'amount_minor' => $amount, 'fee_returned_minor' => $feeShare,
                'reason' => $reason, 'idempotency_key' => $idempotencyKey, 'entry_id' => $entry->id,
            ])->save();
            $row->forceFill(['refunded_minor' => $row->refunded_minor + $amount])->save();

            $this->webhooks->emit($row->merchant, $row->api_key_id, 'refund.succeeded', $refund->load('entry')->toApi() + ['payment_refunded_minor' => $row->refunded_minor]);

            return $refund;
        });
    }

    /** Payment requests nobody paid in time. Returns how many. */
    public function expireOverdue(): int
    {
        $count = 0;
        PaymentIntent::where('status', 'requires_payment')->where('expires_at', '<=', now())->orderBy('created_at')
            ->each(function (PaymentIntent $intent) use (&$count) {
                DB::transaction(function () use ($intent, &$count) {
                    $row = PaymentIntent::whereKey($intent->id)->lockForUpdate()->first();
                    if ($row->status !== 'requires_payment') {
                        return;
                    }
                    $row->forceFill(['status' => 'expired', 'closed_at' => now()])->save();
                    if ($row->source === 'api') {
                        $this->webhooks->emit($row->merchant, $row->api_key_id, 'payment.expired', $row->toApi());
                    }
                    $count++;
                });
            });

        return $count;
    }

    private function settle(User $payer, string $intentId, string $ledgerKey): PaymentIntent
    {
        $intent = PaymentIntent::whereKey($intentId)->lockForUpdate()->with('merchant')->first();
        $this->assertPayable($intent, $payer); // again, under the lock: one payer only
        $merchant = $intent->merchant;
        $wallet = $payer->wallet;

        $locked = LedgerAccount::whereKey([$wallet->id, $merchant->wallet_id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $from = $locked[$wallet->id];
        $to = $locked[$merchant->wallet_id];
        $amount = $intent->amount_minor;
        if ($from->balance_minor < $amount) {
            throw new DomainException('insufficient_funds', 'الرصيد غير كافٍ.', 422);
        }
        $this->limits->assertCanSend($payer->fresh(), $from, $amount);
        if ($to->status !== AccountStatus::Active) {
            throw new DomainException('merchant_inactive', 'حساب التاجر غير فعّال.', 403);
        }

        $fee = intdiv($amount * $merchant->fee_bp + 5_000, 10_000);
        $postings = [Posting::debit($from, $amount), Posting::credit($to, $amount - $fee)];
        if ($fee > 0) {
            $postings[] = Posting::credit($this->accounts->system('SYS-FEES'), $fee);
        }
        $entry = $this->ledger->post(EntryType::Payment, 'دفع إلى '.$merchant->name, $postings, $ledgerKey, $payer, [
            'payment' => $intent->id,
            'merchant_id' => $merchant->id,
            'reference' => $intent->merchant_reference,
            'fee_minor' => 0, // the customer pays no fee; the merchant's is in `merchant_fee_minor`
            'merchant_fee_minor' => $fee,
            'note' => $intent->description,
            'counterparty' => [
                'from' => ['name' => RecipientResolver::maskName($payer->name), 'wallet' => $from->number],
                'to' => ['name' => $merchant->name, 'wallet' => $to->number],
            ],
        ]);

        $intent->forceFill([
            'status' => 'succeeded', 'payer_user_id' => $payer->id, 'entry_id' => $entry->id,
            'fee_minor' => $fee, 'paid_at' => now(), 'closed_at' => now(),
        ])->save();
        $this->aml->check($payer, $from, $entry, $amount, 'out');
        $this->webhooks->emit($merchant, $intent->api_key_id, 'payment.succeeded', $intent->load('entry')->toApi());

        return $intent;
    }

    private function assertPayable(PaymentIntent $intent, User $payer): void
    {
        if ($intent->status === 'succeeded') {
            throw new DomainException('payment_already_paid', 'دُفع هذا الطلب مسبقاً.', 409);
        }
        if (! $intent->isPayable()) {
            throw new DomainException('payment_not_payable', 'انتهت صلاحية طلب الدفع أو أُلغي.', 409);
        }
        $this->merchants->assertActive($intent->merchant);
        if ($intent->merchant->owner_user_id === $payer->id) {
            throw new DomainException('self_payment', 'لا يمكنك الدفع لحساب التاجر الخاص بك.', 422);
        }
        if ($payer->wallet === null) {
            throw new DomainException('wallet_not_found', 'لا توجد محفظة لهذا الحساب بعد.', 404);
        }
    }
}
