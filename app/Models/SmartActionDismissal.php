<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SmartActionDismissal extends Model
{
    protected $guarded = ['id'];

    public function apprentice(): BelongsTo
    {
        return $this->belongsTo(Apprentice::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dismissed_by');
    }
}
