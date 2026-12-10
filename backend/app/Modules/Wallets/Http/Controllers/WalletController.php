<?php

namespace App\Modules\Wallets\Http\Controllers;

use App\Modules\Ledger\Enums\EntryType;
use App\Modules\Ledger\Http\Resources\LineResource;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Wallets\Http\Resources\WalletResource;
use App\Shared\Exceptions\DomainException;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** GET /wallet and its statement, for the signed-in customer only. */
class WalletController
{
    public function show(Request $request): JsonResponse
    {
        return ApiResponse::ok(new WalletResource($this->wallet($request)));
    }

    public function transactions(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'type' => ['nullable', Rule::enum(EntryType::class)],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $wallet = $this->wallet($request);

        $page = $wallet->lines()
            ->with(['entry', 'account'])
            ->when($filters['type'] ?? null, fn ($q, $t) => $q->whereHas('entry', fn ($e) => $e->where('type', $t)))
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', $d))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->where('created_at', '<', now()->parse($d)->addDay()))
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 20);

        return ApiResponse::paginated($page, LineResource::class);
    }

    private function wallet(Request $request): LedgerAccount
    {
        $wallet = $request->user()->wallet;
        if ($wallet === null) {
            throw new DomainException('wallet_not_found', 'لا توجد محفظة لهذا الحساب بعد.', 404);
        }

        return $wallet;
    }
}
