<?php

namespace App\Modules\Ledger\Http\Resources;

use App\Modules\Ledger\Models\JournalEntry;
use App\Modules\Ledger\Models\JournalLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** A journal entry with all its lines, for staff. @mixin JournalEntry */
class EntryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'reference' => $this->reference,
            'type' => $this->type->value,
            'type_label' => $this->type->label(),
            'description' => $this->description,
            'posted_at' => $this->posted_at->toIso8601String(),
            'created_by' => $this->creator ? ['id' => $this->creator->id, 'name' => $this->creator->name] : null,
            'reverses' => $this->reverses?->reference,
            'reversed_by' => $this->reversedBy?->reference,
            'metadata' => $this->metadata,
            'lines' => $this->lines->map(fn (JournalLine $l) => [
                'account' => $l->account->number,
                'account_name' => $l->account->name_ar ?? $l->account->owner?->name,
                'direction' => $l->direction->value,
                'amount_minor' => $l->amount_minor,
                'currency' => $l->currency,
                'balance_after_minor' => $l->balance_after_minor,
            ])->values(),
        ];
    }
}
