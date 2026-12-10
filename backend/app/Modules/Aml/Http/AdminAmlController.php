<?php

namespace App\Modules\Aml\Http;

use App\Modules\Aml\Models\AmlAlert;
use App\Shared\Audit\Audit;
use App\Shared\Exceptions\DomainException;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /admin/aml/alerts: compliance reviews what the rules flagged (aml.review). */
class AdminAmlController
{
    public function __construct(private readonly Audit $audit) {}

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'status' => ['nullable', 'in:open,cleared,escalated'],
            'rule' => ['nullable', Rule::in(array_keys(AmlAlert::RULE_LABELS))],
            'user_id' => ['nullable', 'integer'],
        ]);
        $page = AmlAlert::query()
            ->where('status', $f['status'] ?? 'open')
            ->when($f['rule'] ?? null, fn ($q, $r) => $q->where('rule', $r))
            ->when($f['user_id'] ?? null, fn ($q, $u) => $q->where('user_id', $u))
            ->with(['user', 'reviewer'])
            ->orderByRaw("CASE severity WHEN 'high' THEN 0 WHEN 'medium' THEN 1 ELSE 2 END")->orderBy('id')
            ->paginate(25);

        return ApiResponse::ok(collect($page->items())->map(fn ($a) => self::present($a))->values(), [
            'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(),
        ]);
    }

    public function resolve(Request $request, AmlAlert $alert): JsonResponse
    {
        $data = $request->validate([
            'resolution' => ['required', 'in:cleared,escalated'],
            'note' => ['required', 'string', 'min:5', 'max:500'],
        ]);
        if ($alert->status !== 'open') {
            throw new DomainException('alert_closed', 'تمت مراجعة هذا التنبيه مسبقاً.', 409);
        }
        $alert->forceFill([
            'status' => $data['resolution'], 'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(), 'review_note' => $data['note'],
        ])->save();
        $this->audit->record('aml.alert_'.$data['resolution'], $alert, ['rule' => $alert->rule]);

        return ApiResponse::ok(self::present($alert->load(['user', 'reviewer'])));
    }

    /** @return array<string, mixed> */
    public static function present(AmlAlert $a): array
    {
        return [
            'id' => $a->id,
            'rule' => $a->rule,
            'rule_label' => AmlAlert::RULE_LABELS[$a->rule] ?? $a->rule,
            'severity' => $a->severity,
            'status' => $a->status,
            'status_label' => AmlAlert::STATUS_LABELS[$a->status],
            'user' => ['id' => $a->user->id, 'name' => $a->user->name, 'phone' => $a->user->phone],
            'details' => $a->details,
            'review_note' => $a->review_note,
            'reviewed_by' => $a->reviewer?->name,
            'created_at' => $a->created_at->toIso8601String(),
        ];
    }
}
