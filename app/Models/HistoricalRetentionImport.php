<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HistoricalRetentionImport extends Model
{
    protected $fillable = [
        'batch_uuid',
        'source_reference',
        'filename',
        'file_sha256',
        'date_from',
        'date_to',
        'mapping',
        'status',
        'row_counts',
        'created_by',
        'applied_by',
        'applied_at',
        'reversed_by',
        'reversed_at',
    ];

    protected function casts(): array
    {
        return [
            'date_from' => 'date',
            'date_to' => 'date',
            'mapping' => 'array',
            'row_counts' => 'array',
            'applied_at' => 'datetime',
            'reversed_at' => 'datetime',
        ];
    }

    public function observations(): HasMany
    {
        return $this->hasMany(HistoricalRetentionObservation::class, 'import_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
