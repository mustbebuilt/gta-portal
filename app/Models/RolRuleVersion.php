<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RolRuleVersion extends Model
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_ARCHIVED = 'archived';

    protected $fillable = [
        'version_code',
        'name',
        'status',
        'review_threshold',
        'priority_threshold',
        'max_score',
        'lookback_months',
        'min_attendance_sessions',
        'falling_score_policy',
        'weights',
        'marker_configs',
        'created_by',
        'approved_by',
        'approved_at',
        'activated_at',
        'change_notes',
    ];

    protected function casts(): array
    {
        return [
            'review_threshold' => 'integer',
            'priority_threshold' => 'integer',
            'max_score' => 'integer',
            'lookback_months' => 'integer',
            'min_attendance_sessions' => 'integer',
            'weights' => 'array',
            'marker_configs' => 'array',
            'approved_at' => 'datetime',
            'activated_at' => 'datetime',
        ];
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
