<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PostCompletionAccess extends Model
{
    protected $table = 'post_completion_access';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'confirmed_exit_date' => 'date',
            'read_only_until' => 'date',
            'contact_agreed' => 'boolean',
            'destination_opt_out_at' => 'datetime',
        ];
    }

    public function apprentice(): BelongsTo
    {
        return $this->belongsTo(Apprentice::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
