<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProgressReviewDraft extends Model
{
    use HasFactory;

    protected $attributes = ['version' => 1, 'state' => 'Draft'];

    protected $fillable = ['apprentice_id', 'author_id', 'review_appointment_id', 'draft_token', 'fields', 'source_snapshot'];

    protected function casts(): array
    {
        return ['fields' => 'array', 'source_snapshot' => 'array', 'history' => 'array', 'version' => 'integer'];
    }

    public function apprentice(): BelongsTo
    {
        return $this->belongsTo(Apprentice::class);
    }

    /**
     * Reviews still needing staff work. A review whose frozen version already has an unwithdrawn
     * completed signed record is finished, even though the draft row keeps its signing state.
     */
    public function scopeOpenWork(Builder $query): Builder
    {
        return $query->whereIn('state', ['Draft', 'Ready for signatures'])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('signed_review_records')
                ->whereColumn('signed_review_records.progress_review_draft_id', 'progress_review_drafts.id')
                ->whereNotNull('signed_review_records.checked_at')
                ->whereNull('signed_review_records.withdrawn_at'));
    }
}
