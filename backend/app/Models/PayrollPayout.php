<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayrollPayout extends Model
{
    protected $fillable = [
        'payroll_run_item_id',
        'method',
        'reference',
        'currency_code',
        'exchange_rate',
        'amount',
        'amount_base',
        'paid_by',
        'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'exchange_rate' => 'decimal:8',
            'amount' => 'decimal:2',
            'amount_base' => 'decimal:2',
            'paid_at' => 'datetime',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(PayrollRunItem::class, 'payroll_run_item_id');
    }
}
