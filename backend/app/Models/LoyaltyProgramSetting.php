<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LoyaltyProgramSetting extends Model
{
    protected $fillable = [
        'is_enabled',
        'points_per_base_currency',
        'redemption_points_per_base_currency',
    ];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'points_per_base_currency' => 'decimal:3',
            'redemption_points_per_base_currency' => 'decimal:3',
        ];
    }
}
