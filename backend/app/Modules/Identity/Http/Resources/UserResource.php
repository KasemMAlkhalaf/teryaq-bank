<?php

namespace App\Modules\Identity\Http\Resources;

use App\Modules\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin User */
class UserResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'phone' => $this->phone,
            'phone_verified' => $this->phone_verified_at !== null,
            'email' => $this->email,
            'locale' => $this->locale,
            'kyc' => [
                'level' => (int) $this->kyc_level,
                'label' => config("bank.kyc.levels.{$this->kyc_level}.label_ar"),
            ],
            'pin_set' => $this->pin_hash !== null,
            'security_hold_until' => $this->onSecurityHold() ? $this->security_hold_until->toIso8601String() : null,
            'roles' => $this->whenLoaded('roles', fn () => $this->roles->pluck('name')->values()),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
