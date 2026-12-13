<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApprenticeStretchAssignment extends Model
{
    protected $guarded = ['id'];

    protected $attributes = [
        'status' => 'Offered',
        'version' => 1,
    ];

    public function apprentice(): BelongsTo
    {
        return $this->belongsTo(Apprentice::class);
    }

    public function challenge(): BelongsTo
    {
        return $this->belongsTo(ProgrammeStretchChallenge::class, 'challenge_id');
    }

    public function offeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'offered_by');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    protected function casts(): array
    {
        return [
            'agreed_due_date' => 'date',
            'submitted_at' => 'datetime',
            'completed_at' => 'datetime',
            'version' => 'integer',
            'history' => 'array',
        ];
    }
}
