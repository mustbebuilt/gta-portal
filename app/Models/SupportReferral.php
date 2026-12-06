<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupportReferral extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_LINKED_EXISTING = 'linked_existing';
    public const STATUS_PLAN_OPENED = 'plan_opened';
    public const STATUS_DECLINED = 'declined';
    public const STATUS_CLOSED = 'closed';

    public const STATUS_LABELS = [
        self::STATUS_PENDING => 'Awaiting Support review',
        self::STATUS_LINKED_EXISTING => 'Linked to existing Support Plan',
        self::STATUS_PLAN_OPENED => 'Support Plan opened',
        self::STATUS_DECLINED => 'No Support Plan required',
        self::STATUS_CLOSED => 'Closed',
    ];

    protected $fillable = [
        'apprentice_id',
        'referred_by',
        'reason',
        'status',
        'outcome_note',
        'reviewed_by',
        'reviewed_at',
        'support_plan_id',
        'support_concern_id',
        'request_token',
        'version',
        'history',
    ];

    protected function casts(): array
    {
        return [
            'apprentice_id' => 'integer',
            'referred_by' => 'integer',
            'reviewed_by' => 'integer',
            'support_plan_id' => 'integer',
            'support_concern_id' => 'integer',
            'reviewed_at' => 'datetime',
            'version' => 'integer',
            'history' => 'array',
        ];
    }

    public function apprentice(): BelongsTo
    {
        return $this->belongsTo(Apprentice::class);
    }

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referred_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function supportPlan(): BelongsTo
    {
        return $this->belongsTo(SupportPlan::class, 'support_plan_id');
    }

    public function supportConcern(): BelongsTo
    {
        return $this->belongsTo(SupportConcern::class, 'support_concern_id');
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? ucfirst(str_replace('_', ' ', (string) $this->status));
    }

    /**
     * Permitted summary safe for Retention staff: exposes referral status and outcome
     * without disclosing Support Plan details, case notes, or safeguarding data.
     */
    public function retentionSummary(): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'status_label' => $this->statusLabel(),
            'referred_at' => $this->created_at?->format('j M Y'),
            'referred_by_name' => $this->referrer?->name ?? 'Staff member',
            'reason' => $this->reason,
            'reviewed_at' => $this->reviewed_at?->format('j M Y'),
            'outcome_summary' => $this->status === self::STATUS_PENDING
                ? 'Awaiting Support team review'
                : ($this->outcome_note ?: $this->statusLabel()),
        ];
    }
}
