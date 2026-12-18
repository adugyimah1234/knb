<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentWebhook extends Model
{
    protected $fillable = [
        'provider',
        'provider_integration_id',
        'event',
        'event_key',
        'payload',
        'signature',
        'ip_address',
        'processed_at',
        'status',
        'ip_address',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'processed_at' => 'datetime',
        ];
    }
}
