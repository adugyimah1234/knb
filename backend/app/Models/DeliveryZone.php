<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DeliveryZone extends Model
{
    protected $fillable = [
        'name', 'code', 'description', 'postal_codes', 'regions', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'postal_codes' => 'array',
            'regions' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function rates(): HasMany
    {
        return $this->hasMany(DeliveryZoneRate::class);
    }
}
