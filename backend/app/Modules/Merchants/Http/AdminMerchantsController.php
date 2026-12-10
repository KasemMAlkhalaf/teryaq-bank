<?php

namespace App\Modules\Merchants\Http;

use App\Modules\Merchants\Models\Merchant;
use App\Modules\Merchants\Services\MerchantService;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /admin/merchants: review queue and lifecycle (merchants.review). */
class AdminMerchantsController
{
    public function __construct(private readonly MerchantService $merchants) {}

    public function index(Request $request): JsonResponse
    {
        $status = $request->validate(['status' => ['nullable', 'in:pending,active,suspended,rejected']])['status'] ?? 'pending';
        $page = Merchant::where('status', $status)->with(['owner', 'wallet'])->orderBy('id')->paginate(25);

        return ApiResponse::ok(collect($page->items())->map(fn ($m) => $this->present($m))->values(), [
            'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(),
        ]);
    }

    public function approve(Request $request, Merchant $merchant): JsonResponse
    {
        $fee = $request->validate(['fee_bp' => ['nullable', 'integer', 'min:0', 'max:1000']])['fee_bp'] ?? null;

        return ApiResponse::ok($this->present($this->merchants->approve($request->user(), $merchant, $fee)->load(['owner', 'wallet'])));
    }

    public function reject(Request $request, Merchant $merchant): JsonResponse
    {
        return $this->status($request, $merchant, 'reject');
    }

    public function suspend(Request $request, Merchant $merchant): JsonResponse
    {
        return $this->status($request, $merchant, 'suspend');
    }

    public function reinstate(Request $request, Merchant $merchant): JsonResponse
    {
        return $this->status($request, $merchant, 'reinstate');
    }

    private function status(Request $request, Merchant $merchant, string $action): JsonResponse
    {
        $reason = $request->validate(['reason' => [$action === 'reinstate' ? 'nullable' : 'required', 'string', 'min:5', 'max:255']])['reason'] ?? null;

        return ApiResponse::ok($this->present($this->merchants->setStatus($request->user(), $merchant, $action, $reason)->load(['owner', 'wallet'])));
    }

    private function present(Merchant $m): array
    {
        return MerchantController::present($m) + [
            'owner' => ['id' => $m->owner->id, 'name' => $m->owner->name, 'phone' => $m->owner->phone, 'kyc_level' => (int) $m->owner->kyc_level],
        ];
    }
}
