<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Models\Role;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;

/** GET /api/v1/admin/roles — the roles and what each may do (staff only). */
class AdminRolesController
{
    public function __invoke(): JsonResponse
    {
        return ApiResponse::ok(Role::with('permissions:id,name')->orderBy('id')->get()->map(fn (Role $role) => [
            'name' => $role->name,
            'label_ar' => $role->label_ar,
            'label_en' => $role->label_en,
            'permissions' => $role->permissions->pluck('name')->values(),
        ]));
    }
}
