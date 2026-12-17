<?php

namespace App\Modules\Merchants\Http;

use App\Modules\Merchants\Models\PaymentMandate;
use App\Modules\Merchants\Services\MandateService;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /merchant-api/mandates: automatic payments, from the merchant's server (API key). */
class MerchantMandatesController
{
    public function __construct(private readonly MandateService $mandates) {}

    public function create(Request $request): JsonResponse
    {
        $data = $request->validate([
            'max_amount_minor' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'interval_days' => ['required', 'integer', 'min:1', 'max:366'],
            'description' => ['required', 'string', 'max:140'],
            'reference' => ['nullable', 'string', 'max:100'],
        ]);
        $mandate = $this->mandates->create($request->attributes->get('merchant'), $request->attributes->get('merchant_key'), $data, (string) $request->header('Idempotency-Key'));

        return ApiResponse::created($mandate->toApi());
    }

    public function show(Request $request, string $mandate): JsonResponse
    {
        return ApiResponse::ok($this->mandate($request, $mandate)->toApi());
    }

    public function cancel(Request $request, string $mandate): JsonResponse
    {
        return ApiResponse::ok($this->mandates->end($this->mandate($request, $mandate), 'merchant')->toApi());
    }

    public function charge(Request $request, string $mandate): JsonResponse
    {
        $data = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'reference' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:140'],
        ]);
        $intent = $this->mandates->charge($this->mandate($request, $mandate), $request->attributes->get('merchant_key'), $data, (string) $request->header('Idempotency-Key'));

        return ApiResponse::created($intent->load('entry')->toApi());
    }

    /** Another merchant's mandate is simply not found. */
    private function mandate(Request $request, string $id): PaymentMandate
    {
        return PaymentMandate::where('merchant_id', $request->attributes->get('merchant')->id)->findOrFail($id);
    }
}
