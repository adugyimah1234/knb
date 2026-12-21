<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryMovement extends Model
{
    use HasFactory;

    protected $fillable = [
        'product_id',
        'store_location_id',
        'product_variant_id',
        'product_batch_id',
        'user_id',
        'type',
        'quantity_change',
        'unit_cost_snapshot',
        'running_balance',
        'correlation_id',
        'reference',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'quantity_change' => 'decimal:3',
            'unit_cost_snapshot' => 'decimal:4',
            'running_balance' => 'decimal:3',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(StoreLocation::class, 'store_location_id');
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class, 'reference', 'sale_number');
    }
}
