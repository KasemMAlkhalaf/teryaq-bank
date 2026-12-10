<?php

namespace App\Modules\Ledger\Http\Controllers;

use App\Modules\Ledger\Enums\AccountStatus;
use App\Modules\Ledger\Enums\AccountType;
use App\Modules\Ledger\Http\Resources\AccountResource;
use App\Modules\Ledger\Http\Resources\EntryResource;
use App\Modules\Ledger\Http\Resources\LineResource;
use App\Modules\Ledger\Models\JournalEntry;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Services\LedgerAccounts;
use App\Modules\Ledger\Services\LedgerVerifier;
use App\Shared\Audit\Audit;
use App\Shared\Http\ApiResponse;
use App\Shared\Support\SyrianPhone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Staff view of the books: accounts, statements, entries, integrity, freezes. */
class AdminLedgerController
{
    public function __construct(
        private readonly LedgerAccounts $accounts,
        private readonly Audit $audit,
    ) {}

    public function accounts(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'type' => ['nullable', Rule::enum(AccountType::class)],
            'status' => ['nullable', Rule::enum(AccountStatus::class)],
            'search' => ['nullable', 'string', 'max:50'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $search = trim((string) ($filters['search'] ?? ''));
        $digits = preg_replace('/\s+/', '', SyrianPhone::westernDigits($search));
        $phone = SyrianPhone::normalize($search);

        $page = LedgerAccount::query()
            ->with('owner')
            ->when($filters['type'] ?? null, fn ($q, $t) => $q->where('type', $t))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($search !== '', function ($q) use ($search, $digits, $phone) {
                $q->where(function ($q) use ($search, $digits, $phone) {
                    $q->where('number', 'ilike', $digits.'%')
                        ->orWhere('name_ar', 'ilike', '%'.$search.'%')
                        ->orWhereHas('owner', fn ($o) => $o->where('name', 'ilike', '%'.$search.'%')
                            ->when($phone, fn ($o) => $o->orWhere('phone', $phone)));
                });
            })
            ->orderByRaw("type = 'system' desc")->orderBy('id')
            ->paginate($filters['per_page'] ?? 25);

        return ApiResponse::paginated($page, AccountResource::class);
    }

    /** Opening a customer's account is a data access: it is audited. */
    public function account(Request $request, LedgerAccount $account): JsonResponse
    {
        if ($account->owner_user_id !== null) {
            $this->audit->record('account.viewed', $account);
        }

        return ApiResponse::ok(new AccountResource($account->load('owner')));
    }

    public function lines(Request $request, LedgerAccount $account): JsonResponse
    {
        $perPage = $request->validate(['per_page' => ['nullable', 'integer', 'min:1', 'max:100']])['per_page'] ?? 25;
        $page = $account->lines()->with(['entry', 'account'])->orderByDesc('id')->paginate((int) $perPage);

        return ApiResponse::paginated($page, LineResource::class);
    }

    public function entry(string $reference): JsonResponse
    {
        $entry = JournalEntry::where('reference', strtoupper($reference))
            ->with(['lines.account.owner', 'creator', 'reverses', 'reversedBy'])
            ->firstOrFail();

        return ApiResponse::ok(new EntryResource($entry));
    }

    public function verify(LedgerVerifier $verifier): JsonResponse
    {
        return ApiResponse::ok($verifier->run());
    }

    public function freeze(Request $request, LedgerAccount $account): JsonResponse
    {
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']])['reason'];

        return ApiResponse::ok(new AccountResource($this->accounts->freeze($account, $reason, $request->user())->load('owner')));
    }

    public function unfreeze(Request $request, LedgerAccount $account): JsonResponse
    {
        return ApiResponse::ok(new AccountResource($this->accounts->unfreeze($account, $request->user())->load('owner')));
    }
}
