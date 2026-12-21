<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InventoryValuationReconciliation extends Model
{
    protected $fillable = [
        'reconciliation_date',
        'ledger_account_ids',
        'inventory_value',
        'ledger_balance',
        'variance',
        'unpriced_stock_quantity',
        'status',
        'computed_at',
    ];

    protected function casts(): array
    {
        return [
            'reconciliation_date' => 'date',
            'ledger_account_ids' => 'array',
            'inventory_value' => 'decimal:2',
            'ledger_balance' => 'decimal:2',
            'variance' => 'decimal:2',
            'unpriced_stock_quantity' => 'decimal:3',
            'computed_at' => 'datetime',
        ];
    }
}
