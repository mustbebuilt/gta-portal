<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DailyPriorityDigest extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'digest_date' => 'date',
            'item_count' => 'integer',
            'items' => 'array',
            'sent_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
