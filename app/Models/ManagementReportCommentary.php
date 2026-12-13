<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ManagementReportCommentary extends Model
{
    protected $guarded = ['id'];

    protected $attributes = ['version' => 1];

    public function pack(): BelongsTo
    {
        return $this->belongsTo(ManagementPack::class, 'management_pack_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    protected function casts(): array
    {
        return [
            'expected_improvement_date' => 'date',
            'version' => 'integer',
            'history' => 'array',
        ];
    }
}
