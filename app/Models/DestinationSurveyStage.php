<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DestinationSurveyStage extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'due_date' => 'date',
            'reminder_due_date' => 'date',
            'token_expires_at' => 'datetime',
            'sent_at' => 'datetime',
            'reminder_sent_at' => 'datetime',
            'responded_at' => 'datetime',
            'in_motor_industry' => 'boolean',
            'promoted' => 'boolean',
            'wants_careers_advice' => 'boolean',
            'wants_further_training' => 'boolean',
            'prefer_not_to_say' => 'boolean',
        ];
    }

    public function apprentice(): BelongsTo
    {
        return $this->belongsTo(Apprentice::class);
    }

    public function careersPrompt(): BelongsTo
    {
        return $this->belongsTo(CareersPrompt::class, 'careers_prompt_id');
    }
}
