<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvitationTracking extends Model
{
    protected $table = 'invitation_tracking';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'original_invited_at' => 'datetime',
            'latest_invited_at' => 'datetime',
            'expires_at' => 'datetime',
            'reminder_24h_sent_at' => 'datetime',
            'reminder_day3_sent_at' => 'datetime',
            'escalated_day5_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
