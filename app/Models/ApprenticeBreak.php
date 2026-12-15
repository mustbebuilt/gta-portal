<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApprenticeBreak extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'restricted_reason' => 'encrypted',
            'start_date' => 'date',
            'expected_return_date' => 'date',
            'next_contact_date' => 'date',
            'apprentice_proposed_date' => 'date',
            'apprentice_replied_at' => 'datetime',
            'employer_proposed_date' => 'date',
            'employer_replied_at' => 'datetime',
            'conflict_flagged_at' => 'datetime',
            'conflict_resolved_at' => 'datetime',
            'prompt_anchor_date' => 'date',
            'prompt_10d_sent_at' => 'datetime',
            'prompt_5d_sent_at' => 'datetime',
            'alert_2d_sent_at' => 'datetime',
            'actual_return_date' => 'date',
            'missed_learning_summary' => 'array',
            'suggested_revised_end_date' => 'date',
            'restarted_at' => 'datetime',
        ];
    }

    public function apprentice(): BelongsTo
    {
        return $this->belongsTo(Apprentice::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function restarter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'restarted_by');
    }
}
