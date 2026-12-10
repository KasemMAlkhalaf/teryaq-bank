<?php

namespace App\Modules\Agents\Http;

use App\Modules\Agents\CashOutService;
use App\Modules\Agents\Models\CashOutRequest;
use App\Modules\Wallets\Fees;
use App\Shared\Http\ApiResponse;
use App\Shared\Support\SyrianPhone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The customer's cash-outs: ask (PIN + Idempotency-Key), list, cancel. */
class WithdrawalController
{
    public function __construct(private readonly CashOutService $cashOuts) {}

    public function index(Request $request): JsonResponse
    {
        $rows = CashOutRequest::where('user_id', $request->user()->id)->orderByDesc('id')->limit(20)->get();

        return ApiResponse::ok($rows->map(fn ($r) => self::present($r))->values());
    }

    /** Fee quote for an amount, before asking for the PIN. */
    public function quote(Request $request): JsonResponse
    {
        $amount = (int) $request->validate(['amount_minor' => ['required', 'integer', 'min:1']])['amount_minor'];
        $fee = Fees::for('cash_out', $amount);

        return ApiResponse::ok(['amount_minor' => $amount, 'fee_minor' => $fee, 'total_minor' => $amount + $fee]);
    }

    public function store(Request $request): JsonResponse
    {
        $request->merge(['pin' => SyrianPhone::westernDigits(trim((string) $request->input('pin')))]);
        $data = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'pin' => ['required', 'string', 'digits:6'],
        ]);
        $row = $this->cashOuts->request($request->user(), (int) $data['amount_minor'], $data['pin'], (string) $request->header('Idempotency-Key'));

        return ApiResponse::created(self::present($row));
    }

    public function cancel(Request $request, CashOutRequest $withdrawal): JsonResponse
    {
        return ApiResponse::ok(self::present($this->cashOuts->cancel($request->user(), $withdrawal)));
    }

    /** @return array<string, mixed> */
    public static function present(CashOutRequest $r): array
    {
        $open = $r->status === 'pending' && $r->expires_at->isFuture();

        return [
            'id' => $r->id,
            'amount_minor' => $r->amount_minor,
            'fee_minor' => $r->fee_minor,
            'total_minor' => $r->amount_minor + $r->fee_minor,
            'status' => $r->status,
            'status_label' => CashOutRequest::STATUS_LABELS[$r->status],
            // Only the owner ever gets this, and only while it can be used.
            'code' => $open ? $r->code : null,
            'expires_at' => $r->expires_at->toIso8601String(),
            'created_at' => $r->created_at->toIso8601String(),
            'closed_at' => $r->closed_at?->toIso8601String(),
        ];
    }
}
