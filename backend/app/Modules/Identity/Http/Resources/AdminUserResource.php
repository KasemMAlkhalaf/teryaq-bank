<?php

namespace App\Modules\Identity\Http\Resources;

use App\Modules\Identity\Models\User;
use Illuminate\Http\Request;

/**
 * A user as staff see them: the public profile plus account state.
 *
 * @mixin User
 */
class AdminUserResource extends UserResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'status' => $this->status,
            'suspended_at' => $this->suspended_at?->toIso8601String(),
            'suspension_reason' => $this->suspension_reason,
            'last_login_at' => $this->last_login_at?->toIso8601String(),
        ];
    }
}
