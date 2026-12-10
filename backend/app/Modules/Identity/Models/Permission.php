<?php

namespace App\Modules\Identity\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Permission extends Model
{
    protected $fillable = ['name', 'label_ar'];

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class);
    }
}
