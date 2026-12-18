<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ChannelWebhookSubscription extends Model
{
    protected $hidden = ['secret'];

    protected $fillable = [
        'sales_channel_id',
        'url',
        'secret',
        'event_types',
        'is_active',
        'last_delivered_at',
    ];

    protected function casts(): array
    {
        return [
            'secret' => 'encrypted',
            'event_types' => 'array',
            'is_active' => 'boolean',
            'last_delivered_at' => 'datetime',
        ];
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(SalesChannel::class, 'sales_channel_id');
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(ChannelWebhookDelivery::class);
    }
}
