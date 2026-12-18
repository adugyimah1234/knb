<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StoreLocation extends Model
{
    protected $fillable = [
        'code',
        'name',
        'location_type',
        'phone',
        'email',
        'address',
        'city',
        'region',
        'country',
        'latitude',
        'longitude',
        'timezone',
        'currency',
        'is_primary',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'is_primary' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function productStocks(): HasMany
    {
        return $this->hasMany(LocationStock::class, 'store_location_id');
    }
}
