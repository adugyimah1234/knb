<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Sale extends Model
{
    use HasFactory;

    protected $fillable = [
        'sale_number',
        'client_order_id',
        'client_payload_hash',
        'client_completed_at',
        'offline_synced_at',
        'has_inventory_conflict',
        'cashier_id',
        'store_location_id',
        'sales_channel_id',
        'external_order_id',
        'external_payload_hash',
        'customer_id',
        'coupon_id',
        'customer_name',
        'customer_phone',
        'customer_email',
        'discount_total',
        'shipping_total',
        'amount_paid',
        'balance_due',
        'currency',
        'exchange_rate',
        'subtotal',
        'base_subtotal',
        'base_tax_total',
        'base_total',
        'tax_total',
        'total',
        'payment_method',
        'status',
        'source',
        'delivery_status',
        'rider_id',
        'tracking_token',
        'carrier_name',
        'carrier_tracking_number',
    ];

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'tax_total' => 'decimal:2',
            'total' => 'decimal:2',
            'amount_paid' => 'decimal:2',
            'balance_due' => 'decimal:2',
            'exchange_rate' => 'decimal:8',
            'base_subtotal' => 'decimal:2',
            'base_tax_total' => 'decimal:2',
            'base_total' => 'decimal:2',
            'client_completed_at' => 'datetime',
            'offline_synced_at' => 'datetime',
            'has_inventory_conflict' => 'boolean',
        ];
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    public function rider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rider_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(StoreLocation::class, 'store_location_id');
    }

    public function salesChannel(): BelongsTo
    {
        return $this->belongsTo(SalesChannel::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SalePayment::class);
    }

    public function paymentTransactions(): HasMany
    {
        return $this->hasMany(PaymentTransaction::class);
    }

    public function returns(): HasMany
    {
        return $this->hasMany(SaleReturn::class);
    }

    public function offlineStockConflicts(): HasMany
    {
        return $this->hasMany(OfflineStockConflict::class);
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(SaleAddress::class);
    }

    public function notes(): HasMany
    {
        return $this->hasMany(SaleNote::class);
    }

    public function statusEvents(): HasMany
    {
        return $this->hasMany(SaleStatusEvent::class);
    }
}
