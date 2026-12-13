<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReportConfigurableTarget extends Model
{
    protected $guarded = ['id'];

    protected $attributes = ['direction' => 'min', 'unit' => '%', 'version' => 1];

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    protected function casts(): array
    {
        return [
            'target_value' => 'float',
            'amber_floor' => 'float',
            'version' => 'integer',
            'history' => 'array',
        ];
    }
}
