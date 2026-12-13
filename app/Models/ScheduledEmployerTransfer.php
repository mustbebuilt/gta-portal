<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ScheduledEmployerTransfer extends Model
{
    protected $fillable = [
        'apprentice_id',
        'from_employer_id',
        'to_employer_id',
        'effective_on',
        'reason',
        'status',
        'created_by',
        'applied_at',
    ];

    protected function casts(): array
    {
        return [
            'effective_on' => 'date',
            'applied_at' => 'datetime',
        ];
    }

    public function apprentice(): BelongsTo
    {
        return $this->belongsTo(Apprentice::class);
    }

    public function fromEmployer(): BelongsTo
    {
        return $this->belongsTo(Employer::class, 'from_employer_id');
    }

    public function toEmployer(): BelongsTo
    {
        return $this->belongsTo(Employer::class, 'to_employer_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
