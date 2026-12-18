<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OutboundNotification extends Model
{
    protected $table = 'notifications';

    protected $fillable = [
        'uuid',
        'notifiable_type',
        'notifiable_id',
        'channel',
        'provider_integration_id',
        'provider_message_id',
        'type',
        'recipient',
        'data',
        'attempt_count',
        'sent_at',
        'status',
        'error',
    ];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'read_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }

    public function providerIntegration(): BelongsTo
    {
        return $this->belongsTo(ProviderIntegration::class);
    }
}
