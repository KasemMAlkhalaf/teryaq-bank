<?php

namespace App\Modules\Kyc\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A file of a KYC submission, on the private disk. Only streamed to compliance staff. */
class KycDocument extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected $hidden = ['path'];

    public const KINDS = ['front' => 'وجه الوثيقة', 'back' => 'ظهر الوثيقة', 'selfie' => 'صورة شخصية مع الوثيقة'];

    public function submission(): BelongsTo
    {
        return $this->belongsTo(KycSubmission::class, 'submission_id');
    }
}
