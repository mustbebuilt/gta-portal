<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeliveryPlanQualitySample extends Model
{
    public const FINDINGS = [
        'satisfactory' => 'Satisfactory',
        'follow_up_needed' => 'Follow-up needed',
        'concern' => 'Concern raised',
    ];

    protected $fillable = [
        'individual_delivery_plan_id',
        'apprentice_id',
        'plan_hash',
        'sampled_by',
        'sampled_at',
        'finding',
        'notes',
        'follow_up_action',
    ];

    protected function casts(): array
    {
        return [
            'sampled_at' => 'datetime',
        ];
    }

    public function sampler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sampled_by');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(IndividualDeliveryPlan::class, 'individual_delivery_plan_id');
    }
}
