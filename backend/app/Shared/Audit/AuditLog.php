<?php

namespace App\Shared\Audit;

use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One audit entry. Append-only: written through {@see Audit}, never changed.
 * The database refuses UPDATE/DELETE too (trigger), this is the app-side guard.
 */
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['properties' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit entries are append-only.'));
        static::deleting(fn () => throw new LogicException('Audit entries are append-only.'));
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /** @param Builder<AuditLog> $query */
    public function scopeFor(Builder $query, string $subjectType, int $subjectId): void
    {
        $query->where('subject_type', $subjectType)->where('subject_id', $subjectId);
    }
}
