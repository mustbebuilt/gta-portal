<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupportWeeklyMeetingEntry extends Model
{
    protected $table = 'support_weekly_meeting_entries';

    protected $fillable = [
        'meeting_date',
        'apprentice_id',
        'register_scope',
        'recorded_by',
        'owner_id',
        'request_token',
        'agenda_reasons',
        'outcome_code',
        'impact_rating',
        'next_review_date',
        'action_due_date',
        'support_shared_action_id',
        'private_notes',
        'shareable_summary',
        'reminder_history',
        'version',
        'history',
    ];

    protected $hidden = ['private_notes', 'history'];

    protected function casts(): array
    {
        return [
            'meeting_date' => 'date',
            'apprentice_id' => 'integer',
            'recorded_by' => 'integer',
            'owner_id' => 'integer',
            'agenda_reasons' => 'array',
            'next_review_date' => 'date',
            'action_due_date' => 'date',
            'support_shared_action_id' => 'integer',
            'private_notes' => 'encrypted',
            'reminder_history' => 'array',
            'version' => 'integer',
            'history' => 'array',
        ];
    }

    public function apprentice(): BelongsTo
    {
        return $this->belongsTo(Apprentice::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function sharedAction(): BelongsTo
    {
        return $this->belongsTo(SupportSharedAction71::class, 'support_shared_action_id');
    }
}
