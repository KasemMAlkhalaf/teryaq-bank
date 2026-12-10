<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Enums\RoleName;
use App\Modules\Identity\Http\Resources\AdminUserResource;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\UserAdminService;
use App\Shared\Http\ApiResponse;
use App\Shared\Support\SyrianPhone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /admin/users: list, inspect, suspend, roles. */
class AdminUsersController
{
    public function __construct(private readonly UserAdminService $users) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', Rule::enum(RoleName::class)],
            'status' => ['nullable', 'in:active,suspended'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = User::query()
            ->with('roles')
            ->when($filters['search'] ?? null, function ($q, string $search) {
                $phone = SyrianPhone::normalize($search);
                $q->where(fn ($q) => $q
                    ->where('name', 'ilike', '%'.addcslashes($search, '%_\\').'%')
                    ->orWhere('email', 'ilike', '%'.addcslashes($search, '%_\\').'%')
                    ->when($phone, fn ($q) => $q->orWhere('phone', $phone)));
            })
            ->when($filters['role'] ?? null, fn ($q, $role) => $q->whereHas('roles', fn ($r) => $r->where('name', $role)))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 25);

        return ApiResponse::paginated($page, AdminUserResource::class);
    }

    public function show(User $user): JsonResponse
    {
        return ApiResponse::ok(new AdminUserResource($user->load('roles')));
    }

    public function suspend(Request $request, User $user): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);

        return ApiResponse::ok(new AdminUserResource($this->users->suspend($request->user(), $user, $data['reason'])->load('roles')));
    }

    public function unsuspend(Request $request, User $user): JsonResponse
    {
        return ApiResponse::ok(new AdminUserResource($this->users->unsuspend($request->user(), $user)->load('roles')));
    }

    public function grantRole(Request $request, User $user): JsonResponse
    {
        $data = $request->validate(['role' => ['required', Rule::enum(RoleName::class)]]);

        return ApiResponse::ok(new AdminUserResource($this->users->grantRole($request->user(), $user, RoleName::from($data['role']))->load('roles')));
    }

    public function revokeRole(Request $request, User $user, string $role): JsonResponse
    {
        $name = RoleName::tryFrom($role) ?? abort(404);

        return ApiResponse::ok(new AdminUserResource($this->users->revokeRole($request->user(), $user, $name)->load('roles')));
    }
}
