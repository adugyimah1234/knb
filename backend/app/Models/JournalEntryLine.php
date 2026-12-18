<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class JournalEntryLine extends Model
{
    protected $fillable = [
        'journal_entry_id',
        'ledger_account_id',
        'cost_centre_id',
        'currency_code',
        'exchange_rate',
        'debit',
        'credit',
        'debit_base',
        'credit_base',
        'description',
    ];

    protected function casts(): array
    {
        return [
            'exchange_rate' => 'decimal:8',
            'debit' => 'decimal:2',
            'credit' => 'decimal:2',
            'debit_base' => 'decimal:2',
            'credit_base' => 'decimal:2',
        ];
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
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
