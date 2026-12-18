<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LocationStock extends Model
{
    protected $table = 'location_stock';

    protected $fillable = [
        'store_location_id',
        'product_id',
        'product_variant_id',
        'stock',
        'reserved_stock',
        'reorder_level',
    ];

    protected function casts(): array
    {
        return [
            'stock' => 'decimal:3',
            'reserved_stock' => 'decimal:3',
            'reorder_level' => 'decimal:3',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(StoreLocation::class, 'store_location_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }
}
