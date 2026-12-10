<?php

namespace App\Modules\Kyc\Http;

use App\Modules\Kyc\KycService;
use App\Modules\Kyc\Models\KycDocument;
use App\Modules\Kyc\Models\KycSubmission;
use App\Shared\Audit\Audit;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** /admin/kyc: identity review queue (kyc.review). */
class AdminKycController
{
    public function __construct(private readonly KycService $kyc) {}

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['status' => ['nullable', 'in:pending,approved,rejected'], 'user_id' => ['nullable', 'integer']]);
        // One customer's history (any status), or a status queue (pending by default).
        $page = KycSubmission::query()
            ->when($f['user_id'] ?? null, fn ($q, $u) => $q->where('user_id', $u)->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s)))
            ->when(! isset($f['user_id']), fn ($q) => $q->where('status', $f['status'] ?? 'pending'))
            // A queue is worked oldest first; a customer's history newest first.
            ->with('user')->orderBy('id', isset($f['user_id']) ? 'desc' : 'asc')->paginate(25);

        return ApiResponse::ok(collect($page->items())->map(fn ($s) => $this->present($s, false))->values(), [
            'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(),
        ]);
    }

    public function show(Request $request, KycSubmission $submission): JsonResponse
    {
        // The full ID number is personal data: who opened it is recorded.
        app(Audit::class)->record('kyc.submission_viewed', $submission);

        return ApiResponse::ok($this->present($submission->load(['user', 'documents', 'reviewer']), true));
    }

    public function document(Request $request, KycSubmission $submission, KycDocument $document): StreamedResponse
    {
        abort_unless($document->submission_id === $submission->id, 404);

        return $this->kyc->stream($request->user(), $document);
    }

    public function approve(Request $request, KycSubmission $submission): JsonResponse
    {
        return ApiResponse::ok($this->present($this->kyc->approve($request->user(), $submission)->load('user'), false));
    }

    public function reject(Request $request, KycSubmission $submission): JsonResponse
    {
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']])['reason'];

        return ApiResponse::ok($this->present($this->kyc->reject($request->user(), $submission, $reason)->load('user'), false));
    }

    /** @return array<string, mixed> */
    private function present(KycSubmission $s, bool $detail): array
    {
        return [
            'id' => $s->id,
            'status' => $s->status,
            'status_label' => KycSubmission::STATUS_LABELS[$s->status],
            'user' => ['id' => $s->user->id, 'name' => $s->user->name, 'phone' => $s->user->phone, 'kyc_level' => (int) $s->user->kyc_level],
            'id_type' => $s->id_type,
            'id_type_label' => KycSubmission::ID_TYPES[$s->id_type],
            // The full number only on the detail page (opening it is audited by document views).
            'id_number' => $detail ? $s->id_number : $s->maskedIdNumber(),
            'full_name' => $s->full_name,
            'birth_date' => $s->birth_date->toDateString(),
            'rejection_reason' => $s->rejection_reason,
            'reviewed_by' => $s->reviewer?->name,
            'reviewed_at' => $s->reviewed_at?->toIso8601String(),
            'submitted_at' => $s->created_at->toIso8601String(),
            'documents' => $detail ? $s->documents->map(fn (KycDocument $d) => [
                'id' => $d->id, 'kind' => $d->kind, 'kind_label' => KycDocument::KINDS[$d->kind], 'mime' => $d->mime, 'size' => $d->size,
            ])->values() : null,
        ];
    }
}
