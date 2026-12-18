<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApiClient extends Model
{
    protected $hidden = ['secret_hash'];

    protected $fillable = [
        'name',
        'key_id',
        'secret_hash',
        'allowed_ips',
        'allowed_origins',
        'scopes',
        'rate_limit_per_minute',
        'sales_channel_id',
        'is_active',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'allowed_ips' => 'array',
            'allowed_origins' => 'array',
            'scopes' => 'array',
            'is_active' => 'boolean',
            'expires_at' => 'datetime',
        ];
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(SalesChannel::class, 'sales_channel_id');
    }
}
