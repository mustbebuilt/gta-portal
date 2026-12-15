<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SeniorBroadcast extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'target_filter' => 'array',
            'confirmed_at' => 'datetime',
            'dispatched_at' => 'datetime',
        ];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
