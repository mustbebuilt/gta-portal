<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A Manager's nomination for the apprentice's Tutor to consider Blue recognition. It never changes the rating itself. */
class BragBlueNomination extends Model
{
    protected $fillable = ['apprentice_id', 'nominated_by', 'evidence_items', 'note', 'status', 'decided_by', 'decided_at', 'decision_note', 'recognition_id'];

    protected function casts(): array
    {
        return ['evidence_items' => 'array', 'decided_at' => 'datetime', 'apprentice_id' => 'integer', 'nominated_by' => 'integer', 'decided_by' => 'integer', 'recognition_id' => 'integer'];
    }

    public function nominator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'nominated_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
