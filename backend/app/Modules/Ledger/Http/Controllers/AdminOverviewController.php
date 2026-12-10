<?php

namespace App\Modules\Ledger\Http\Controllers;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Permissions;
use App\Modules\Ledger\Enums\AccountType;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Services\LedgerVerifier;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * GET /admin/overview — the staff dashboard's home: what is waiting for
 * this person (only the queues their permissions cover) and, for those who
 * may read the books, where the money is and whether the ledger checks out.
 */
class AdminOverviewController
{
    public function __invoke(Request $request, LedgerVerifier $verifier): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $can = fn (string $p) => $user->hasPermission($p);

        $queues = array_filter([
            'kyc_pending' => $can(Permissions::KYC_REVIEW) ? DB::table('kyc_submissions')->where('status', 'pending')->count() : null,
            'aml_open' => $can(Permissions::AML_REVIEW) ? DB::table('aml_alerts')->where('status', 'open')->count() : null,
            'merchants_pending' => $can(Permissions::MERCHANTS_REVIEW) ? DB::table('merchants')->where('status', 'pending')->count() : null,
            'ledger_requests_pending' => $can(Permissions::LEDGER_VIEW) ? DB::table('ledger_requests')->where('status', 'pending')->count() : null,
            'cash_outs_pending' => $can(Permissions::LEDGER_VIEW) ? DB::table('cash_out_requests')->where('status', 'pending')->count() : null,
            'bills_processing' => $can(Permissions::LEDGER_VIEW) ? DB::table('bill_payments')->where('status', 'processing')->count() : null,
        ], fn ($v) => $v !== null);

        $data = ['queues' => $queues];

        if ($can(Permissions::LEDGER_VIEW)) {
            $sum = fn (AccountType $t) => (int) LedgerAccount::where('type', $t)->sum('balance_minor');
            $count = fn (AccountType $t) => LedgerAccount::where('type', $t)->count();
            $since = Carbon::now((string) config('bank.timezone'))->startOfDay()->utc();
            $today = DB::table('journal_entries as e')
                ->join('journal_lines as l', fn ($j) => $j->on('l.entry_id', '=', 'e.id')->where('l.direction', 'debit'))
                ->where('e.posted_at', '>=', $since)
                ->groupBy('e.type')
                ->selectRaw('e.type, count(DISTINCT e.id) AS n, sum(l.amount_minor) AS total')
                ->get();

            $data['money'] = [
                'customer_wallets' => ['count' => $count(AccountType::CustomerWallet), 'balance_minor' => $sum(AccountType::CustomerWallet)],
                'merchant_wallets' => ['count' => $count(AccountType::MerchantWallet), 'balance_minor' => $sum(AccountType::MerchantWallet)],
                'agent_floats' => ['count' => $count(AccountType::AgentWallet), 'balance_minor' => $sum(AccountType::AgentWallet)],
                'system' => LedgerAccount::where('type', AccountType::System)->orderBy('id')->get()
                    ->map(fn ($a) => ['id' => $a->id, 'number' => $a->number, 'name' => $a->name_ar, 'balance_minor' => $a->balance_minor])->values(),
                'today' => $today->map(fn ($r) => ['type' => $r->type, 'entries' => (int) $r->n, 'volume_minor' => (int) $r->total])->values(),
            ];
            // The full check reads every line; once a minute is plenty for a home page.
            $report = Cache::remember('admin-overview-ledger-check', 60, fn () => $verifier->run());
            $data['ledger'] = ['ok' => $report['ok'], 'checked_at' => $report['checked_at'], 'entries' => $report['entries']];
        }

        $data['customers'] = ['count' => User::whereHas('roles', fn ($q) => $q->where('name', 'customer'))->count()];

        return ApiResponse::ok($data);
    }
}
