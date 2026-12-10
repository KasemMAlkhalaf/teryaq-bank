<?php

namespace App\Modules\Bills\Http;

use App\Modules\Bills\BillPaymentService;
use App\Modules\Bills\Models\BillPayment;
use App\Shared\Http\ApiResponse;
use App\Shared\Support\SyrianPhone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /bills: billers, inquiry, payment (PIN + Idempotency-Key), history. */
class BillController
{
    public function __construct(private readonly BillPaymentService $bills) {}

    public function billers(): JsonResponse
    {
        return ApiResponse::ok(BillPaymentService::billers());
    }

    public function inquire(Request $request): JsonResponse
    {
        $data = $request->validate([
            'biller' => ['required', Rule::in(array_keys(config('bank.billers')))],
            'account' => ['required', 'string', 'max:40'],
        ]);
        $bill = $this->bills->inquire($data['biller'], $data['account']);

        return ApiResponse::ok([
            'biller' => $bill->biller,
            'biller_name' => config("bank.billers.{$bill->biller}.name_ar"),
            'account' => $bill->account,
            'customer_name' => $bill->customerName,
            'amount_minor' => $bill->amountMinor,
            'period' => $bill->period,
            'due_date' => $bill->dueDate,
            'partial' => (bool) config("bank.billers.{$bill->biller}.partial"),
        ]);
    }

    public function pay(Request $request): JsonResponse
    {
        $request->merge(['pin' => SyrianPhone::westernDigits(trim((string) $request->input('pin')))]);
        $data = $request->validate([
            'biller' => ['required', Rule::in(array_keys(config('bank.billers')))],
            'account' => ['required', 'string', 'max:40'],
            'amount_minor' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'pin' => ['required', 'string', 'digits:6'],
        ], ['pin.digits' => 'الرقم السري من 6 أرقام.']);
        $payment = $this->bills->pay($request->user(), $data['biller'], $data['account'], (int) $data['amount_minor'], $data['pin'], (string) $request->header('Idempotency-Key'));

        return ApiResponse::created($payment->toApi() + ['balance_after_minor' => $request->user()->wallet()->first()->balance_minor]);
    }

    public function index(Request $request): JsonResponse
    {
        $rows = BillPayment::where('user_id', $request->user()->id)->orderByDesc('id')->limit(30)->get();

        return ApiResponse::ok($rows->map->toApi()->values());
    }

    /** Staff: payments by status (processing ones need watching). */
    public function admin(Request $request): JsonResponse
    {
        $status = $request->validate(['status' => ['nullable', 'in:processing,paid,refunded']])['status'] ?? 'processing';
        $page = BillPayment::where('status', $status)->with('user')->orderByDesc('id')->paginate(25);

        return ApiResponse::ok(collect($page->items())->map(fn ($p) => $p->toApi() + ['user' => ['id' => $p->user->id, 'name' => $p->user->name, 'phone' => $p->user->phone]])->values(), [
            'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(),
        ]);
    }
}
