<?php

namespace App\Modules\Agents\Http;

use App\Modules\Agents\AgentService;
use App\Modules\Agents\CashOutService;
use App\Modules\Ledger\Http\Resources\LineResource;
use App\Shared\Http\ApiResponse;
use App\Shared\Support\SyrianPhone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The agent's point of sale: float, cash-in, cash-out, statement. */
class AgentController
{
    public function __construct(
        private readonly AgentService $agents,
        private readonly CashOutService $cashOuts,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $float = $this->agents->float($request->user());

        return ApiResponse::ok([
            'number' => $float->number,
            'number_display' => $float->formattedNumber(),
            'business_name' => $float->name_ar,
            'balance_minor' => $float->balance_minor,
            'status' => $float->status->value,
            'status_label' => $float->status->label(),
        ]);
    }

    public function cashIn(Request $request): JsonResponse
    {
        $data = $this->validated($request, [
            'to' => ['required', 'string', 'max:30'],
            'amount_minor' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'pin' => ['required', 'string', 'digits:6'],
        ]);
        $entry = $this->agents->cashIn($request->user(), $data['to'], (int) $data['amount_minor'], $data['pin'], (string) $request->header('Idempotency-Key'));
        $float = $entry->lines->first(fn ($l) => $l->direction->value === 'debit');

        return ApiResponse::created([
            'reference' => $entry->reference,
            'amount_minor' => (int) $float->amount_minor,
            'fee_minor' => (int) ($entry->metadata['fee_minor'] ?? 0),
            'customer' => $entry->metadata['counterparty']['to'] ?? null,
            'float_balance_after_minor' => $float->balance_after_minor,
            'posted_at' => $entry->posted_at->toIso8601String(),
        ]);
    }

    public function cashOut(Request $request): JsonResponse
    {
        $data = $this->validated($request, [
            'phone' => ['required', 'string', 'max:30'],
            'code' => ['required', 'string', 'digits:6'],
            'amount_minor' => ['required', 'integer', 'min:1'],
            'pin' => ['required', 'string', 'digits:6'],
        ]);
        $float = $this->agents->float($request->user());
        $done = $this->cashOuts->complete($request->user(), $float, $data['phone'], $data['code'], (int) $data['amount_minor'], $data['pin'], (string) $request->header('Idempotency-Key'));

        return ApiResponse::ok([
            'message' => 'سلّم العميل المبلغ نقداً.',
            'pay_cash_minor' => $done->amount_minor,
            'reference' => $done->settleEntry->reference,
            'float_balance_after_minor' => $float->fresh()->balance_minor,
        ]);
    }

    public function transactions(Request $request): JsonResponse
    {
        $float = $this->agents->float($request->user());
        $page = $float->lines()->with(['entry', 'account'])->orderByDesc('id')->paginate(20);

        return ApiResponse::paginated($page, LineResource::class);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, array $rules): array
    {
        foreach (['amount_minor', 'pin', 'code'] as $digits) {
            if ($request->has($digits)) {
                $request->merge([$digits => SyrianPhone::westernDigits(trim((string) $request->input($digits)))]);
            }
        }

        return $request->validate($rules, ['pin.digits' => 'الرقم السري من 6 أرقام.', 'code.digits' => 'رمز السحب من 6 أرقام.']);
    }
}
