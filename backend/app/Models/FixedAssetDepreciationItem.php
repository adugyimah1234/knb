<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FixedAssetDepreciationItem extends Model
{
    protected $fillable = [
        'fixed_asset_id',
        'period_end',
        'depreciation_amount',
        'accumulated_before',
        'accumulated_after',
    ];

    protected function casts(): array
    {
        return [
            'period_end' => 'date',
            'depreciation_amount' => 'decimal:2',
            'accumulated_before' => 'decimal:2',
            'accumulated_after' => 'decimal:2',
        ];
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(FixedAsset::class, 'fixed_asset_id');
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(FixedAssetDepreciationRun::class, 'fixed_asset_depreciation_run_id');
    }
}
