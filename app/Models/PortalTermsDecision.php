<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PortalTermsDecision extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'terms_version_id',
        'version',
        'body_hash',
        'decision',
        'actor_id',
        'reason',
        'decided_at',
        'created_at',
    ];

    protected $casts = [
        'decided_at' => 'datetime',
        'created_at' => 'datetime',
    ];
}
