<?php

namespace App\Shared\Http\Controllers;

use App\Shared\Audit\AuditLog;
use App\Shared\Http\ApiResponse;
use App\Shared\Http\Resources\AuditLogResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /admin/audit-logs (permission audit.view), newest first. */
class AuditLogController
{
    public function __invoke(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'action' => ['nullable', 'string', 'max:80'],
            'actor_id' => ['nullable', 'integer'],
            'subject_type' => ['nullable', 'string', 'max:60'],
            'subject_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = AuditLog::query()
            ->with('actor:id,name,phone')
            // "seller." matches every seller.* action.
            ->when($filters['action'] ?? null, fn ($q, $a) => str_ends_with($a, '.')
                ? $q->where('action', 'like', addcslashes($a, '%_\\').'%')
                : $q->where('action', $a))
            ->when($filters['actor_id'] ?? null, fn ($q, $id) => $q->where('actor_id', $id))
            ->when($filters['subject_type'] ?? null, fn ($q, $t) => $q->where('subject_type', $t))
            ->when($filters['subject_id'] ?? null, fn ($q, $id) => $q->where('subject_id', $id))
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', $d))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->where('created_at', '<=', $d))
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 50);

        return ApiResponse::paginated($page, AuditLogResource::class);
    }
}
