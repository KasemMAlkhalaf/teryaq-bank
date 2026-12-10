<?php

namespace App\Modules\Agents\Http;

use App\Modules\Agents\AgentService;
use App\Modules\Identity\Models\User;
use App\Modules\Ledger\Enums\AccountType;
use App\Modules\Ledger\Http\Resources\AccountResource;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /admin/agents: the agent network (agents.manage). */
class AdminAgentsController
{
    public function __construct(private readonly AgentService $agents) {}

    public function index(Request $request): JsonResponse
    {
        $page = LedgerAccount::where('type', AccountType::AgentWallet)->with('owner')->orderBy('id')->paginate(50);

        return ApiResponse::paginated($page, AccountResource::class);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'business_name' => ['required', 'string', 'min:3', 'max:150'],
        ]);
        $account = $this->agents->register(User::findOrFail($data['user_id']), $data['business_name'], $request->user());

        return ApiResponse::created(new AccountResource($account->load('owner')));
    }
}
