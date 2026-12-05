<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PortalTermsVersion extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'version',
        'effective_date',
        'body',
        'body_hash',
        'state',
        'enabled',
        'created_by',
        'published_by',
        'published_at',
    ];

    protected $casts = [
        'effective_date' => 'date',
        'enabled' => 'boolean',
        'published_at' => 'datetime',
    ];
}
