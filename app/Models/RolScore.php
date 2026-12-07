<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RolScore extends Model
{
    public const BAND_NOT_ASSESSED = 'not_assessed';
    public const BAND_LOW = 'low';
    public const BAND_REVIEW = 'review';
    public const BAND_PRIORITY = 'priority';

    protected $fillable = [
        'apprentice_id',
        'rule_version_id',
        'rule_version_code',
        'calculated_at',
        'source_period_start',
        'source_period_end',
        'run_key',
        'trigger_source',
        'assessed',
        'score',
        'band',
        'points_by_factor',
        'reasons',
        'missing_inputs',
        'inputs_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'apprentice_id' => 'integer',
            'rule_version_id' => 'integer',
            'calculated_at' => 'datetime',
            'source_period_start' => 'date',
            'source_period_end' => 'date',
            'assessed' => 'boolean',
            'score' => 'integer',
            'points_by_factor' => 'array',
            'reasons' => 'array',
            'missing_inputs' => 'array',
            'inputs_snapshot' => 'array',
        ];
    }

    public function apprentice(): BelongsTo
    {
        return $this->belongsTo(Apprentice::class);
    }

    public function ruleVersion(): BelongsTo
    {
        return $this->belongsTo(RolRuleVersion::class, 'rule_version_id');
    }

    public function displayLabel(): string
    {
        return $this->assessed && $this->score !== null
            ? $this->score.'%'
            : 'Not yet assessed';
    }
}
