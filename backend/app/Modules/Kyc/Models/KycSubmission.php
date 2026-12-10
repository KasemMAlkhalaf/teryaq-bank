<?php

namespace App\Modules\Kyc\Models;

use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An identity review request (KYC level 2). The ID number is stored encrypted. */
class KycSubmission extends Model
{
    protected $guarded = ['*'];

    protected $hidden = ['id_number', 'id_number_hash'];

    public const STATUS_LABELS = ['pending' => 'قيد المراجعة', 'approved' => 'مقبول', 'rejected' => 'مرفوض'];

    public const ID_TYPES = ['national_id' => 'البطاقة الشخصية', 'passport' => 'جواز السفر'];

    protected function casts(): array
    {
        return [
            'id_number' => 'encrypted',
            'birth_date' => 'date',
            'reviewed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(KycDocument::class, 'submission_id');
    }

    /** "12345678901" -> "•••••••8901" for staff lists; the full number only on the detail page. */
    public function maskedIdNumber(): string
    {
        $n = (string) $this->id_number;

        return str_repeat('•', max(0, mb_strlen($n) - 4)).mb_substr($n, -4);
    }
}
