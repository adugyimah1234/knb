<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CurrencyRevaluationItem extends Model
{
    protected $fillable = [
        'currency_revaluation_run_id',
        'ledger_account_id',
        'currency_code',
        'exchange_rate',
        'foreign_balance',
        'previous_base_balance',
        'revalued_base_balance',
        'difference_base',
    ];

    protected function casts(): array
    {
        return [
            'exchange_rate' => 'decimal:8',
            'foreign_balance' => 'decimal:2',
            'previous_base_balance' => 'decimal:2',
            'revalued_base_balance' => 'decimal:2',
            'difference_base' => 'decimal:2',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(CurrencyRevaluationRun::class, 'currency_revaluation_run_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'ledger_account_id');
    }
}
