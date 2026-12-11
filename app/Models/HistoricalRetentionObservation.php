<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HistoricalRetentionObservation extends Model
{
    protected $fillable = [
        'import_id',
        'apprentice_id',
        'episode_reference',
        'observation_type',
        'effective_date',
        'evidence_available_date',
        'outcome_status',
        'programme_label',
        'employment_status',
        'employment_loss_date',
        'support_marker_flag',
        'age_band',
        'imd_decile',
        'imd_band',
        'imd_lookup_version',
        'primary_reason',
        'sub_reason',
        'last_employer_id',
        'last_employer_raw',
        'pre_exit_score',
        'aggregate_payload',
        'row_hash',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'effective_date' => 'date',
            'evidence_available_date' => 'date',
            'employment_loss_date' => 'date',
            'aggregate_payload' => 'array',
            'imd_decile' => 'integer',
            'pre_exit_score' => 'integer',
        ];
    }

    public function import(): BelongsTo
    {
        return $this->belongsTo(HistoricalRetentionImport::class, 'import_id');
    }

    public function apprentice(): BelongsTo
    {
        return $this->belongsTo(Apprentice::class);
    }

    public function lastEmployer(): BelongsTo
    {
        return $this->belongsTo(Employer::class, 'last_employer_id');
    }
}
