<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierBillSettlement extends Model
{
    protected $fillable = [
        'supplier_bill_id',
        'ledger_account_id',
        'created_by',
        'settled_on',
        'method',
        'reference',
        'amount',
        'amount_base',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'settled_on' => 'date',
            'amount' => 'decimal:2',
            'amount_base' => 'decimal:2',
        ];
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(SupplierBill::class, 'supplier_bill_id');
    }

    public function ledgerAccount(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
