<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SalesChannel extends Model
{
    protected $hidden = ['configuration'];

    protected $fillable = [
        'code',
        'name',
        'channel_type',
        'store_location_id',
        'price_list_id',
        'currency',
        'stock_allocation_rule',
        'safety_stock',
        'configuration',
        'is_sandbox',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'safety_stock' => 'decimal:3',
            'configuration' => 'encrypted:array',
            'is_sandbox' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(StoreLocation::class, 'store_location_id');
    }

    public function priceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class);
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'channel_product')
            ->withPivot(['is_published', 'published_at'])
            ->withTimestamps();
    }

    public function apiClients(): HasMany
    {
        return $this->hasMany(ApiClient::class);
    }

    public function webhookSubscriptions(): HasMany
    {
        return $this->hasMany(ChannelWebhookSubscription::class);
    }
}
