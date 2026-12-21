<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChannelWebhookDelivery extends Model
{
    protected $fillable = [
        'channel_webhook_subscription_id',
        'event_id',
        'event',
        'topic',
        'payload',
        'attempt_count',
        'response_status',
        'response_body',
        'delivered_at',
        'next_attempt_at',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'delivered_at' => 'datetime',
            'next_attempt_at' => 'datetime',
        ];
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(ChannelWebhookSubscription::class, 'channel_webhook_subscription_id');
    }
}
