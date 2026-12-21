<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CurrencyRevaluationRun extends Model
{
    protected $fillable = [
        'as_of',
        'fx_gain_account_id',
        'fx_loss_account_id',
        'journal_entry_id',
        'created_by',
    ];

    protected function casts(): array
    {
        return ['as_of' => 'date'];
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(CurrencyRevaluationItem::class);
    }
}
