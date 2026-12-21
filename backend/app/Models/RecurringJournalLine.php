<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RecurringJournalLine extends Model
{
    protected $fillable = [
        'ledger_account_id',
        'cost_centre_id',
        'currency_code',
        'exchange_rate',
        'debit',
        'credit',
        'description',
    ];

    protected function casts(): array
    {
        return [
            'exchange_rate' => 'decimal:8',
            'debit' => 'decimal:2',
            'credit' => 'decimal:2',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'ledger_account_id');
    }

    public function costCentre(): BelongsTo
    {
        return $this->belongsTo(CostCentre::class);
    }
}
