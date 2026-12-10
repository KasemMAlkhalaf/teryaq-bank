<?php

namespace App\Modules\Merchants\Http;

use App\Modules\Merchants\Models\Merchant;
use App\Modules\Merchants\Models\PaymentIntent;
use App\Modules\Merchants\Services\PaymentService;
use App\Shared\Exceptions\DomainException;
use App\Shared\Http\ApiResponse;
use App\Shared\Support\SyrianPhone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The customer's side of paying a merchant: what the app shows after
 * scanning a QR code (teryaqpay://pay/{id} or teryaqpay://m/{code}), and
 * the payment itself (PIN + Idempotency-Key).
 */
class PayController
{
    public function __construct(private readonly PaymentService $payments) {}

    public function showIntent(string $intent): JsonResponse
    {
        $row = PaymentIntent::with('merchant')->findOrFail($intent);

        return ApiResponse::ok([
            'id' => $row->id,
            'merchant' => ['name' => $row->merchant->name, 'category' => $row->merchant->category],
            'amount_minor' => $row->amount_minor,
            'currency' => $row->currency,
            'description' => $row->description,
            'reference' => $row->merchant_reference,
            'status' => $row->status,
            'status_label' => PaymentIntent::STATUS_LABELS[$row->status],
            'payable' => $row->isPayable() && $row->merchant->isActive(),
            'fee_minor' => 0,
            'expires_at' => $row->expires_at->toIso8601String(),
        ]);
    }

    public function payIntent(Request $request, string $intent): JsonResponse
    {
        $pin = $this->pin($request);
        $row = PaymentIntent::with(['merchant', 'entry'])->findOrFail($intent);
        $paid = $this->payments->pay($request->user(), $row, $pin, (string) $request->header('Idempotency-Key'));

        return ApiResponse::ok($this->receipt($paid, $request));
    }

    public function showMerchant(string $code): JsonResponse
    {
        $merchant = $this->merchant($code);

        return ApiResponse::ok([
            'code' => $merchant->code,
            'name' => $merchant->name,
            'category' => $merchant->category,
            'category_label' => config("bank.merchants.categories.{$merchant->category}"),
        ]);
    }

    public function payMerchant(Request $request, string $code): JsonResponse
    {
        $pin = $this->pin($request);
        $data = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'note' => ['nullable', 'string', 'max:140'],
        ]);
        $paid = $this->payments->payMerchant($request->user(), $this->merchant($code), (int) $data['amount_minor'], $data['note'] ?? null, $pin, (string) $request->header('Idempotency-Key'));

        return ApiResponse::ok($this->receipt($paid, $request));
    }

    private function merchant(string $code): Merchant
    {
        $merchant = Merchant::where('code', strtoupper($code))->first();
        if ($merchant === null || ! $merchant->isActive()) {
            throw new DomainException('merchant_not_found', 'لا يوجد تاجر فعّال بهذا الرمز.', 404);
        }

        return $merchant;
    }

    private function pin(Request $request): string
    {
        $request->merge(['pin' => SyrianPhone::westernDigits(trim((string) $request->input('pin')))]);

        return $request->validate(['pin' => ['required', 'string', 'digits:6']], ['pin.digits' => 'الرقم السري من 6 أرقام.'])['pin'];
    }

    private function receipt(PaymentIntent $intent, Request $request): array
    {
        $intent->loadMissing(['merchant', 'entry.lines']);
        $mine = $intent->entry->lines->firstWhere('account_id', $request->user()->wallet->id);

        return [
            'payment' => $intent->id,
            'reference' => $intent->entry->reference,
            'merchant' => $intent->merchant->name,
            'amount_minor' => $intent->amount_minor,
            'fee_minor' => 0,
            'balance_after_minor' => $mine?->balance_after_minor,
            'paid_at' => $intent->paid_at->toIso8601String(),
        ];
    }
}
