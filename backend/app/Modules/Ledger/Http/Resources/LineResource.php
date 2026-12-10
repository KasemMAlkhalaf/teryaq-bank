<?php

namespace App\Modules\Ledger\Http\Resources;

use App\Modules\Ledger\Models\JournalLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One line of an account statement. `flow` is in/out from the account
 * holder's point of view (for a wallet, a credit is money in).
 *
 * @mixin JournalLine
 */
class LineResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $in = $this->direction === $this->account->normal_side;

        return [
            'id' => $this->id,
            'reference' => $this->entry->reference,
            'type' => $this->entry->type->value,
            'type_label' => $this->entry->type->label(),
            'description' => $this->entry->description,
            'flow' => $in ? 'in' : 'out',
            'amount_minor' => $this->amount_minor,
            'signed_amount_minor' => $in ? $this->amount_minor : -$this->amount_minor,
            'balance_after_minor' => $this->balance_after_minor,
            // The other side, as the holder should see it (masked names only).
            'counterparty' => $this->entry->metadata['counterparty'][$in ? 'from' : 'to'] ?? null,
            'fee_minor' => $in ? 0 : (int) ($this->entry->metadata['fee_minor'] ?? 0),
            'note' => $this->entry->metadata['note'] ?? null,
            'currency' => $this->currency,
            'posted_at' => $this->entry->posted_at->toIso8601String(),
        ];
    }
}
