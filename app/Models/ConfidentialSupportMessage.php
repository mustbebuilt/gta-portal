<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConfidentialSupportMessage extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'body' => 'encrypted',
            'read_at' => 'datetime',
            'is_urgent_safeguarding' => 'boolean',
            'escalated_to_dsl_at' => 'datetime',
        ];
    }

    public function apprentice(): BelongsTo
    {
        return $this->belongsTo(Apprentice::class);
    }

    public function concern(): BelongsTo
    {
        return $this->belongsTo(SupportConcern::class, 'support_concern_id');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_user_id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_user_id');
    }

    public function escalatedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'escalated_to_user_id');
    }
}
