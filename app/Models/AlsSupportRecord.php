<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlsSupportRecord extends Model
{
    protected $primaryKey = 'support_plan_id';

    public $incrementing = false;

    protected $guarded = [];

    protected $hidden = ['details'];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SupportPlan::class, 'support_plan_id');
    }

    public static function pendingFor(Apprentice $apprentice): ?self
    {
        return self::whereHas('plan', fn ($query) => $query
            ->where('apprentice_id', $apprentice->id)->where('status', '!=', 'Closed'))
            ->get()->first(function (self $record) use ($apprentice): bool {
                $details = $record->details;

                return !isset($details['agreement'])
                    && ($details['agreement_request']['apprentice_user_id'] ?? null) === $apprentice->user_id
                    && ($details['agreement_request']['assessment_version'] ?? null) === ($details['assessment']['version'] ?? null);
            });
    }

    protected function casts(): array
    {
        return ['version' => 'integer', 'details' => 'encrypted:array'];
    }
}
