<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierDebitNote extends Model
{
    protected $fillable = [
        'debit_note_number',
        'supplier_reference',
        'supplier_bill_id',
        'counter_account_id',
        'currency_code',
        'exchange_rate',
        'amount',
        'issued_on',
        'reason',
        'status',
        'created_by',
        'approved_by',
        'approved_at',
    ];

    protected function casts(): array
    {
        return [
            'exchange_rate' => 'decimal:8',
            'amount' => 'decimal:2',
            'issued_on' => 'date',
            'approved_at' => 'datetime',
        ];
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(SupplierBill::class, 'supplier_bill_id');
    }

    public function counterAccount(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'counter_account_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
