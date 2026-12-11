<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RetentionPreventionAction extends Model
{
    public const DELIVERY_STATUSES = ['Planned', 'In progress', 'Completed'];

    public const REVIEW_DECISIONS = ['Continue', 'Revise', 'Close'];

    protected $fillable = [
        'title',
        'what_will_change',
        'primary_reason',
        'sub_reason',
        'contributing_factor',
        'baseline_month',
        'baseline_compare_month',
        'scope_programme_id',
        'scope_group_id',
        'scope_label',
        'owner_id',
        'due_date',
        'review_date',
        'success_criterion',
        'delivery_status',
        'completed_at',
        'review_decision',
        'review_result',
        'review_evidence',
        'reviewed_at',
        'reviewed_by',
        'created_by',
        'version',
        'history',
    ];

    protected function casts(): array
    {
        return [
            'due_date' => 'date',
            'review_date' => 'date',
            'completed_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'history' => 'array',
            'version' => 'integer',
            'scope_programme_id' => 'integer',
            'scope_group_id' => 'integer',
            'owner_id' => 'integer',
            'created_by' => 'integer',
            'reviewed_by' => 'integer',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
