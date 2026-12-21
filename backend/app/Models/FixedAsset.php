<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FixedAsset extends Model
{
    protected $fillable = [
        'asset_number',
        'name',
        'category',
        'acquisition_date',
        'cost',
        'residual_value',
        'useful_life_months',
        'depreciation_method',
        'reducing_balance_rate',
        'currency_code',
        'exchange_rate',
        'fixed_asset_account_id',
        'accumulated_depreciation_account_id',
        'depreciation_expense_account_id',
        'funding_account_id',
        'disposal_proceeds_account_id',
        'disposal_gain_account_id',
        'disposal_loss_account_id',
        'cost_centre_id',
        'accumulated_depreciation',
        'last_depreciated_on',
        'status',
        'acquisition_journal_entry_id',
        'disposal_journal_entry_id',
        'disposed_on',
        'disposal_proceeds',
        'created_by',
        'approved_by',
        'approved_at',
    ];

    protected function casts(): array
    {
        return [
            'acquisition_date' => 'date',
            'cost' => 'decimal:2',
            'residual_value' => 'decimal:2',
            'useful_life_months' => 'integer',
            'reducing_balance_rate' => 'decimal:8',
            'exchange_rate' => 'decimal:8',
            'accumulated_depreciation' => 'decimal:2',
            'last_depreciated_on' => 'date',
            'disposed_on' => 'date',
            'disposal_proceeds' => 'decimal:2',
            'approved_at' => 'datetime',
        ];
    }

    public function assetAccount(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'fixed_asset_account_id');
    }

    public function accumulatedDepreciationAccount(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'accumulated_depreciation_account_id');
    }

    public function depreciationExpenseAccount(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'depreciation_expense_account_id');
    }

    public function fundingAccount(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'funding_account_id');
    }

    public function costCentre(): BelongsTo
    {
        return $this->belongsTo(CostCentre::class);
    }

    public function acquisitionJournal(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'acquisition_journal_entry_id');
    }

    public function disposalJournal(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'disposal_journal_entry_id');
    }

    public function depreciationItems(): HasMany
    {
        return $this->hasMany(FixedAssetDepreciationItem::class);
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
