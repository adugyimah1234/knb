<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DeliveryMethod extends Model
{
    protected $fillable = [
        'name', 'code', 'provider', 'fulfillment_type', 'pickup_address', 'base_fee', 'free_delivery_minimum',
        'estimated_days_min', 'estimated_days_max', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'base_fee' => 'decimal:2',
            'free_delivery_minimum' => 'decimal:2',
            'is_active' => 'boolean',
            'pickup_address' => 'array',
        ];
    }

    public function zoneRates(): HasMany
    {
        return $this->hasMany(DeliveryZoneRate::class);
    }
}
