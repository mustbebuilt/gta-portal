<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RolReviewAction extends Model
{
    public const STATUS_OPEN = 'open';
    public const STATUS_CLOSED = 'closed';

    public const PRIORITY_STANDARD = 'standard';
    public const PRIORITY_HIGH = 'high';
    public const PRIORITY_URGENT = 'urgent';

    public const CONCERN_KEY_DEFAULT = 'rol_retention_review';

    protected $fillable = [
        'apprentice_id',
        'concern_key',
        'status',
        'priority',
        'latest_rol_score_id',
        'latest_score',
        'support_concern_id',
        'trigger_reason',
        'opened_at',
        'last_triggered_at',
        'closed_at',
        'closed_by',
        'closure_note',
        'version',
        'history',
    ];

    protected function casts(): array
    {
        return [
            'apprentice_id' => 'integer',
            'latest_rol_score_id' => 'integer',
            'latest_score' => 'integer',
            'support_concern_id' => 'integer',
            'closed_by' => 'integer',
            'opened_at' => 'datetime',
            'last_triggered_at' => 'datetime',
            'closed_at' => 'datetime',
            'version' => 'integer',
            'history' => 'array',
        ];
    }

    public function apprentice(): BelongsTo
    {
        return $this->belongsTo(Apprentice::class);
    }

    public function latestScoreRecord(): BelongsTo
    {
        return $this->belongsTo(RolScore::class, 'latest_rol_score_id');
    }

    public function supportConcern(): BelongsTo
    {
        return $this->belongsTo(SupportConcern::class, 'support_concern_id');
    }

    public function closedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
