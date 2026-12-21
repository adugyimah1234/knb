<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeliveryZoneRate extends Model
{
    protected $fillable = [
        'delivery_zone_id', 'delivery_method_id', 'minimum_weight',
        'maximum_weight', 'fee',
    ];

    protected function casts(): array
    {
        return [
            'minimum_weight' => 'decimal:3',
            'maximum_weight' => 'decimal:3',
            'fee' => 'decimal:2',
        ];
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(DeliveryZone::class, 'delivery_zone_id');
    }

    public function method(): BelongsTo
    {
        return $this->belongsTo(DeliveryMethod::class, 'delivery_method_id');
    }
}
