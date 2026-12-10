<?php

namespace App\Modules\Merchants\Http;

use App\Modules\Merchants\Models\Merchant;
use App\Modules\Merchants\Models\PaymentIntent;
use App\Modules\Merchants\Services\PaymentService;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /merchant-api: for merchants' servers (Teryaq Market, shops' systems),
 * authenticated with an API key. A merchant only ever sees its own payments.
 */
class MerchantApiController
{
    public function __construct(private readonly PaymentService $payments) {}

    public function create(Request $request): JsonResponse
    {
        $data = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'reference' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:140'],
            'expires_in_minutes' => ['nullable', 'integer', 'min:1', 'max:'.config('bank.payments.max_ttl_minutes')],
            'metadata' => ['nullable', 'array', 'max:20'],
            'metadata.*' => ['nullable', 'string', 'max:200'],
        ]);
        $intent = $this->payments->create($this->merchant($request), $request->attributes->get('merchant_key'), $data, (string) $request->header('Idempotency-Key'));

        return ApiResponse::created($intent->toApi());
    }

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['reference' => ['nullable', 'string', 'max:100'], 'status' => ['nullable', 'in:requires_payment,succeeded,cancelled,expired']]);
        $page = PaymentIntent::where('merchant_id', $this->merchant($request)->id)
            ->when($f['reference'] ?? null, fn ($q, $r) => $q->where('merchant_reference', $r))
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->with('entry')->orderByDesc('created_at')->paginate(50);

        return ApiResponse::ok(collect($page->items())->map->toApi()->values(), [
            'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(),
        ]);
    }

    public function show(Request $request, string $payment): JsonResponse
    {
        return ApiResponse::ok($this->intent($request, $payment)->load(['entry', 'refunds.entry'])->toApi());
    }

    public function cancel(Request $request, string $payment): JsonResponse
    {
        return ApiResponse::ok($this->payments->cancel($this->intent($request, $payment))->toApi());
    }

    public function refund(Request $request, string $payment): JsonResponse
    {
        $data = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);
        $refund = $this->payments->refund($this->intent($request, $payment), (int) $data['amount_minor'], $data['reason'], (string) $request->header('Idempotency-Key'));

        return ApiResponse::created($refund->load('entry')->toApi());
    }

    private function merchant(Request $request): Merchant
    {
        return $request->attributes->get('merchant');
    }

    /** Another merchant's payment is simply not found. */
    private function intent(Request $request, string $id): PaymentIntent
    {
        return PaymentIntent::where('merchant_id', $this->merchant($request)->id)->findOrFail($id);
    }
}
