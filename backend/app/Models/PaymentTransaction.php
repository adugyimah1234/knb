<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentTransaction extends Model
{
    use HasFactory;

    protected $fillable = [
        'transaction_number',
        'sale_id',
        'payment_method_id',
        'provider_integration_id',
        'provider',
        'provider_reference',
        'provider_transaction_id',
        'type',
        'amount',
        'currency',
        'status',
        'provider_payload',
        'checkout_url',
        'paid_at',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'provider_payload' => 'array',
            'paid_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function providerIntegration(): BelongsTo
    {
        return $this->belongsTo(ProviderIntegration::class);
    }
}
