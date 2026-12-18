<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductAttribute extends Model
{
    protected $fillable = [
        'name',
        'slug',
        'type',
        'is_variant_attribute',
        'is_filterable',
    ];

    protected function casts(): array
    {
        return [
            'is_variant_attribute' => 'boolean',
            'is_filterable' => 'boolean',
        ];
    }
}
