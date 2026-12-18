<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PosHoldItem extends Model
{
    protected $fillable = [
        'pos_hold_id',
        'product_id',
        'product_variant_id',
        'product_name',
        'sku',
        'quantity',
    ];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3'];
    }

    public function hold(): BelongsTo
    {
        return $this->belongsTo(PosHold::class, 'pos_hold_id');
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
