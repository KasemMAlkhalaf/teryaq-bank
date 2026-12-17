<?php

namespace App\Modules\Merchants\Services;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\PinService;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Merchants\Models\MerchantApiKey;
use App\Modules\Merchants\Models\PaymentIntent;
use App\Modules\Merchants\Models\PaymentMandate;
use App\Modules\Wallets\Services\Limits;
use App\Shared\Audit\Audit;
use App\Shared\Exceptions\DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Automatic payments (ADR-13).
 *
 * - The merchant asks (maximum per charge, shortest time between charges);
 *   the customer opens teryaqpay://mandate/{id} and approves with the PIN.
 * - The merchant then charges without the customer present. The bank, not the
 *   merchant, enforces the maximum and the interval, and the usual wallet
 *   rules (balance, KYC limits, freeze, security hold) still apply.
 * - Either side ends it at any time, at once.
 */
class MandateService
{
    public function __construct(
        private readonly PaymentService $payments,
        private readonly MerchantService $merchants,
        private readonly PinService $pins,
        private readonly Webhooks $webhooks,
        private readonly Audit $audit,
    ) {}

    /** @param array{max_amount_minor: int, interval_days: int, description: string, reference?: ?string} $data */
    public function create(Merchant $merchant, ?MerchantApiKey $key, array $data, string $idempotencyKey): PaymentMandate
    {
        $this->merchants->assertActive($merchant);
        if ($existing = PaymentMandate::where('merchant_id', $merchant->id)->where('idempotency_key', $idempotencyKey)->first()) {
            if ($existing->max_amount_minor !== (int) $data['max_amount_minor'] || $existing->merchant_reference !== ($data['reference'] ?? null)) {
                throw new DomainException('idempotency_conflict', 'استُخدم مفتاح العملية نفسه لطلب مختلف.', 409);
            }

            return $existing;
        }
        Limits::assertMinimum((int) $data['max_amount_minor']);

        $mandate = new PaymentMandate;
        $mandate->forceFill([
            'id' => PaymentIntent::newId('mnd_'),
            'merchant_id' => $merchant->id,
            'api_key_id' => $key?->id,
            'status' => 'pending',
            'max_amount_minor' => (int) $data['max_amount_minor'],
            'currency' => (string) config('bank.currency'),
            'interval_days' => (int) $data['interval_days'],
            'merchant_reference' => $data['reference'] ?? null,
            'description' => $data['description'],
            'idempotency_key' => $idempotencyKey,
            'expires_at' => now()->addMinutes((int) config('bank.payments.mandate_approval_minutes')),
        ])->save();

        return $mandate;
    }

    public function approve(User $payer, PaymentMandate $mandate, string $pin): PaymentMandate
    {
        if ($mandate->status === 'active' && $mandate->payer_user_id === $payer->id) {
            return $mandate; // a retry
        }
        $this->assertApprovable($mandate, $payer);
        $this->pins->verify($payer, $pin);

        return DB::transaction(function () use ($payer, $mandate) {
            $row = PaymentMandate::whereKey($mandate->id)->lockForUpdate()->with('merchant')->first();
            $this->assertApprovable($row, $payer); // again, under the lock: one payer only
            $row->forceFill(['status' => 'active', 'payer_user_id' => $payer->id, 'approved_at' => now()])->save();
            $this->audit->record('mandate.approved', $row->merchant, ['mandate' => $row->id, 'max_amount_minor' => $row->max_amount_minor], $payer);
            $this->webhooks->emit($row->merchant, $row->api_key_id, 'mandate.approved', $row->toApi());

            return $row;
        });
    }

    /** [by]: customer or merchant. Ending it twice is fine. */
    public function end(PaymentMandate $mandate, string $by, ?User $actor = null): PaymentMandate
    {
        return DB::transaction(function () use ($mandate, $by, $actor) {
            $row = PaymentMandate::whereKey($mandate->id)->lockForUpdate()->with('merchant')->first();
            if ($row->status === 'revoked') {
                return $row;
            }
            $row->forceFill(['status' => 'revoked', 'ended_by' => $by, 'ended_at' => now()])->save();
            $this->audit->record('mandate.revoked', $row->merchant, ['mandate' => $row->id, 'by' => $by], $actor);
            $this->webhooks->emit($row->merchant, $row->api_key_id, 'mandate.revoked', $row->toApi());

            return $row;
        });
    }

    /** @param array{amount_minor: int, reference?: ?string, description?: ?string} $data */
    public function charge(PaymentMandate $mandate, ?MerchantApiKey $key, array $data, string $idempotencyKey): PaymentIntent
    {
        return DB::transaction(function () use ($mandate, $key, $data, $idempotencyKey) {
            // The lock makes retries and parallel charges of one mandate wait for each other.
            $row = PaymentMandate::whereKey($mandate->id)->lockForUpdate()->with(['merchant', 'payer.wallet'])->first();
            $amount = (int) $data['amount_minor'];
            $scoped = "mandate:$idempotencyKey";

            if ($done = PaymentIntent::where('merchant_id', $row->merchant_id)->where('idempotency_key', $scoped)->first()) {
                if ($done->mandate_id !== $row->id || $done->amount_minor !== $amount) {
                    throw new DomainException('idempotency_conflict', 'استُخدم مفتاح العملية نفسه لعملية مختلفة.', 409);
                }

                return $done;
            }
            if ($row->status !== 'active') {
                throw new DomainException('mandate_inactive', 'تفويض الخصم التلقائي غير مفعّل.', 409);
            }
            if ($amount > $row->max_amount_minor) {
                throw new DomainException('mandate_amount_exceeded', 'المبلغ أكبر من الحد الذي وافق عليه العميل.', 422, ['max_amount_minor' => $row->max_amount_minor]);
            }
            Limits::assertMinimum($amount);
            $next = $row->last_charged_at?->copy()->addDays($row->interval_days);
            if ($next?->isFuture()) {
                throw new DomainException('mandate_too_soon', 'لم يحن موعد الخصم التالي بعد.', 409, ['next_charge_at' => $next->toIso8601String()]);
            }

            $intent = $this->payments->chargeMandate($row, $key, $amount, $data['reference'] ?? null, $data['description'] ?? $row->description, $scoped);
            $row->forceFill(['last_charged_at' => now()])->save();

            return $intent;
        });
    }

    private function assertApprovable(PaymentMandate $mandate, User $payer): void
    {
        if ($mandate->currentStatus() !== 'pending') {
            throw new DomainException('mandate_not_pending', 'طلب التفويض هذا مغلق أو انتهت صلاحيته.', 409);
        }
        $this->merchants->assertActive($mandate->merchant);
        if ($mandate->merchant->owner_user_id === $payer->id) {
            throw new DomainException('self_payment', 'لا يمكنك الدفع لحساب التاجر الخاص بك.', 422);
        }
        if ($payer->wallet === null) {
            throw new DomainException('wallet_not_found', 'لا توجد محفظة لهذا الحساب بعد.', 404);
        }
    }
}
