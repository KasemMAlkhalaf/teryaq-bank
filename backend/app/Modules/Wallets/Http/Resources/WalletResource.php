<?php

namespace App\Modules\Wallets\Http\Resources;

use App\Modules\Identity\Models\User;
use App\Modules\Ledger\Models\LedgerAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** The customer's own wallet: balance, number, level and limits. @mixin LedgerAccount */
class WalletResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var User $user */
        $user = $request->user();
        $level = (int) $user->kyc_level;
        $limits = config("bank.kyc.levels.$level");

        return [
            'number' => $this->number,
            'number_display' => $this->formattedNumber(),
            'currency' => $this->currency,
            'balance_minor' => $this->balance_minor,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'kyc' => [
                'level' => $level,
                'label' => $limits['label_ar'],
                'limits' => [
                    'max_balance_minor' => $limits['max_balance_minor'],
                    'daily_out_minor' => $limits['daily_out_minor'],
                    'monthly_out_minor' => $limits['monthly_out_minor'],
                ],
            ],
            'pin_set' => $user->hasPin(),
            'security_hold_until' => $user->onSecurityHold() ? $user->security_hold_until->toIso8601String() : null,
            'opened_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
