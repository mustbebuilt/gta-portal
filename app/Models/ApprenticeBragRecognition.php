<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApprenticeBragRecognition extends Model
{
    protected $guarded = ['id'];

    protected $attributes = [
        'milestone_preserved' => false,
        'revisit_at_next_review' => false,
        'is_current' => true,
        'version' => 1,
    ];

    public function apprentice(): BelongsTo
    {
        return $this->belongsTo(Apprentice::class);
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    protected function casts(): array
    {
        return [
            'effective_date' => 'date',
            'evidence_items' => 'array',
            'milestone_preserved' => 'boolean',
            'revisit_at_next_review' => 'boolean',
            'is_current' => 'boolean',
            'version' => 'integer',
            'history' => 'array',
        ];
    }
}
