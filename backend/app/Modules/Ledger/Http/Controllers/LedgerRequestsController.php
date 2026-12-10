<?php

namespace App\Modules\Ledger\Http\Controllers;

use App\Modules\Ledger\Models\LedgerRequest;
use App\Modules\Ledger\Services\LedgerRequests;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /admin/ledger/requests: postings that need a second person. */
class LedgerRequestsController
{
    public function __construct(private readonly LedgerRequests $requests) {}

    public function index(Request $request): JsonResponse
    {
        $status = $request->validate(['status' => ['nullable', 'in:pending,approved,rejected,failed']])['status'] ?? 'pending';
        $page = LedgerRequest::where('status', $status)->with(['requester', 'reviewer', 'entry'])->orderByDesc('id')->paginate(25);

        return ApiResponse::ok(collect($page->items())->map(fn ($r) => self::present($r))->values(), [
            'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:agent_float,adjustment,reversal'],
            'payload' => ['required', 'array'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);
        $row = $this->requests->create($request->user(), $data['type'], $data['payload'], $data['reason']);

        return ApiResponse::created(self::present($row->load('requester')));
    }

    public function approve(Request $request, LedgerRequest $ledgerRequest): JsonResponse
    {
        $note = $request->validate(['note' => ['nullable', 'string', 'max:500']])['note'] ?? null;
        $row = $this->requests->approve($request->user(), $ledgerRequest, $note);

        return ApiResponse::ok(self::present($row->load(['requester', 'reviewer', 'entry'])));
    }

    public function reject(Request $request, LedgerRequest $ledgerRequest): JsonResponse
    {
        $note = $request->validate(['note' => ['required', 'string', 'min:5', 'max:500']])['note'];

        return ApiResponse::ok(self::present($this->requests->reject($request->user(), $ledgerRequest, $note)->load(['requester', 'reviewer'])));
    }

    /** @return array<string, mixed> */
    public static function present(LedgerRequest $r): array
    {
        return [
            'id' => $r->id,
            'type' => $r->type,
            'type_label' => LedgerRequest::TYPE_LABELS[$r->type],
            'status' => $r->status,
            'status_label' => LedgerRequest::STATUS_LABELS[$r->status],
            'payload' => $r->payload,
            'amount_minor' => $r->amount_minor,
            'reason' => $r->reason,
            'requested_by' => ['id' => $r->requester->id, 'name' => $r->requester->name],
            'reviewed_by' => $r->reviewer ? ['id' => $r->reviewer->id, 'name' => $r->reviewer->name] : null,
            'review_note' => $r->review_note,
            'entry' => $r->entry?->reference,
            'created_at' => $r->created_at->toIso8601String(),
            'reviewed_at' => $r->reviewed_at?->toIso8601String(),
        ];
    }
}
