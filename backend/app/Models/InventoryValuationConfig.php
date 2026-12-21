<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryValuationConfig extends Model
{
    protected $fillable = ['id', 'ledger_account_ids', 'configured_by'];

    protected function casts(): array
    {
        return ['ledger_account_ids' => 'array'];
    }

    public function configurator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'configured_by');
    }
}
