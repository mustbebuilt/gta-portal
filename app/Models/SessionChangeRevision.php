<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SessionChangeRevision extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'changed_fields' => 'array',
            'before_snapshot' => 'array',
            'after_snapshot' => 'array',
            'is_emergency' => 'boolean',
            'undo_expires_at' => 'datetime',
            'undone_at' => 'datetime',
            'dispatched_at' => 'datetime',
        ];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(TrainingSession::class, 'training_session_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(SessionChangeReceipt::class, 'revision_id');
    }

    public function replacementSession(): BelongsTo
    {
        return $this->belongsTo(TrainingSession::class, 'replacement_session_id');
    }
}
