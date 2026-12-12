<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReviewQualitySample extends Model
{
    protected $fillable = [
        'signed_review_record_id',
        'packet_id',
        'checker_id',
        'sampled_at',
        'finding',
        'notes',
        'follow_up',
        'follow_up_owner_id',
        'follow_up_due',
    ];

    protected function casts(): array
    {
        return [
            'sampled_at' => 'datetime',
            'follow_up_due' => 'date',
        ];
    }

    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checker_id');
    }

    public function followUpOwner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'follow_up_owner_id');
    }
}
