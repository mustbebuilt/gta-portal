<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProgrammeStretchChallenge extends Model
{
    protected $guarded = ['id'];

    protected $attributes = ['active' => true];

    public function assignments(): HasMany
    {
        return $this->hasMany(ApprenticeStretchAssignment::class, 'challenge_id');
    }

    protected function casts(): array
    {
        return [
            'ksb_codes' => 'array',
            'active' => 'boolean',
        ];
    }
}
