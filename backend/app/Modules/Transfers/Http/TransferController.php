<?php

namespace App\Modules\Transfers\Http;

use App\Modules\Ledger\Models\JournalEntry;
use App\Modules\Transfers\TransferService;
use App\Shared\Http\ApiResponse;
use App\Shared\Support\SyrianPhone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** POST /transfers/preview and POST /transfers (PIN + Idempotency-Key). */
class TransferController
{
    public function __construct(private readonly TransferService $transfers) {}

    public function preview(Request $request): JsonResponse
    {
        $data = $this->validated($request, withPin: false);

        return ApiResponse::ok($this->transfers->preview($request->user(), $data['to'], (int) $data['amount_minor']));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, withPin: true);
        $entry = $this->transfers->send(
            $request->user(),
            $data['to'],
            (int) $data['amount_minor'],
            $data['note'] ?? null,
            $data['pin'],
            (string) $request->header('Idempotency-Key'),
        );

        return ApiResponse::created(self::receipt($entry, $request->user()->wallet->id));
    }

    /** @return array<string, mixed> */
    public static function receipt(JournalEntry $entry, int $walletId): array
    {
        $mine = $entry->lines->firstWhere('account_id', $walletId);

        return [
            'reference' => $entry->reference,
            'type' => $entry->type->value,
            'amount_minor' => $entry->lines->firstWhere(fn ($l) => $l->account_id !== $walletId && $l->direction->value === 'credit' && $l->account->type->value !== 'system')?->amount_minor,
            'fee_minor' => (int) ($entry->metadata['fee_minor'] ?? 0),
            'total_minor' => $mine?->amount_minor,
            'to' => $entry->metadata['counterparty']['to'] ?? null,
            'note' => $entry->metadata['note'] ?? null,
            'balance_after_minor' => $mine?->balance_after_minor,
            'posted_at' => $entry->posted_at->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $withPin): array
    {
        foreach (['amount_minor', 'pin'] as $digits) {
            if ($request->has($digits)) {
                $request->merge([$digits => SyrianPhone::westernDigits(trim((string) $request->input($digits)))]);
            }
        }

        return $request->validate([
            'to' => ['required', 'string', 'max:30'],
            'amount_minor' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'note' => ['nullable', 'string', 'max:140'],
            ...($withPin ? ['pin' => ['required', 'string', 'digits:6']] : []),
        ], ['pin.digits' => 'الرقم السري من 6 أرقام.']);
    }
}
