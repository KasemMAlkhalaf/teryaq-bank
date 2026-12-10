<?php

namespace App\Modules\Ledger\Http\Resources;

use App\Modules\Ledger\Models\LedgerAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** A ledger account as staff see it. @mixin LedgerAccount */
class AccountResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'number_display' => $this->formattedNumber(),
            'type' => $this->type->value,
            'type_label' => $this->type->label(),
            'name' => $this->name_ar ?? $this->owner?->name,
            'owner' => $this->whenLoaded('owner', fn () => $this->owner ? [
                'id' => $this->owner->id,
                'name' => $this->owner->name,
                'phone' => $this->owner->phone,
                'kyc_level' => (int) $this->owner->kyc_level,
            ] : null),
            'currency' => $this->currency,
            'normal_side' => $this->normal_side->value,
            'balance_minor' => $this->balance_minor,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'frozen_at' => $this->frozen_at?->toIso8601String(),
            'frozen_reason' => $this->frozen_reason,
            'opened_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
