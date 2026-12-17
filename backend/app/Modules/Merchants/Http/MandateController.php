<?php

namespace App\Modules\Merchants\Http;

use App\Modules\Merchants\Models\PaymentMandate;
use App\Modules\Merchants\Services\MandateService;
use App\Shared\Http\ApiResponse;
use App\Shared\Support\SyrianPhone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The customer's automatic payments: look at a request, approve it with the PIN, list, stop. */
class MandateController
{
    public function __construct(private readonly MandateService $mandates) {}

    public function index(Request $request): JsonResponse
    {
        $rows = PaymentMandate::where('payer_user_id', $request->user()->id)->with('merchant')
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")->orderByDesc('approved_at')->limit(50)->get();

        return ApiResponse::ok($rows->map(fn ($m) => $this->present($m))->values());
    }

    public function show(Request $request, string $mandate): JsonResponse
    {
        return ApiResponse::ok($this->present($this->visible($request, $mandate)));
    }

    public function approve(Request $request, string $mandate): JsonResponse
    {
        $request->merge(['pin' => SyrianPhone::westernDigits(trim((string) $request->input('pin')))]);
        $pin = $request->validate(['pin' => ['required', 'string', 'digits:6']], ['pin.digits' => 'الرقم السري من 6 أرقام.'])['pin'];

        return ApiResponse::ok($this->present($this->mandates->approve($request->user(), $this->visible($request, $mandate), $pin)));
    }

    public function revoke(Request $request, string $mandate): JsonResponse
    {
        $row = PaymentMandate::where('payer_user_id', $request->user()->id)->findOrFail($mandate);

        return ApiResponse::ok($this->present($this->mandates->end($row, 'customer', $request->user())));
    }

    /** A request nobody has approved yet, or the customer's own. */
    private function visible(Request $request, string $id): PaymentMandate
    {
        return PaymentMandate::with('merchant')
            ->where(fn ($q) => $q->whereNull('payer_user_id')->orWhere('payer_user_id', $request->user()->id))
            ->findOrFail($id);
    }

    private function present(PaymentMandate $m): array
    {
        $status = $m->currentStatus();

        return [
            'id' => $m->id,
            'merchant' => ['name' => $m->merchant->name, 'category' => $m->merchant->category],
            'description' => $m->description,
            'reference' => $m->merchant_reference,
            'max_amount_minor' => $m->max_amount_minor,
            'currency' => $m->currency,
            'interval_days' => $m->interval_days,
            'status' => $status,
            'status_label' => PaymentMandate::STATUS_LABELS[$status],
            'approvable' => $status === 'pending' && $m->merchant->isActive(),
            'approved_at' => $m->approved_at?->toIso8601String(),
            'last_charged_at' => $m->last_charged_at?->toIso8601String(),
        ];
    }
}
