<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Cart extends Model
{
    protected $fillable = [
        'customer_id', 'session_token', 'cart_token', 'currency', 'fulfillment_type', 'requested_delivery_date', 'status',
        'expires_at', 'billing_address', 'shipping_address', 'coupon_id',
        'shipping_method_code', 'shipping_zone_rate_id', 'shipping_total', 'discount_total',
    ];

    protected function casts(): array
    {
        return [
            'billing_address' => 'array',
            'shipping_address' => 'array',
            'expires_at' => 'datetime',
            'requested_delivery_date' => 'date',
            'shipping_total' => 'decimal:2',
            'discount_total' => 'decimal:2',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(CartItem::class);
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }
}
