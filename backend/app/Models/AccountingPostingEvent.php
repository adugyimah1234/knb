<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingPostingEvent extends Model
{
    protected $fillable = [
        'event_key',
        'source_type',
        'source_id',
        'occurred_on',
        'currency_code',
        'exchange_rate',
        'amounts',
        'status',
        'journal_entry_id',
        'last_error',
        'attempts',
        'posted_at',
    ];

    protected function casts(): array
    {
        return [
            'occurred_on' => 'date',
            'exchange_rate' => 'decimal:8',
            'amounts' => 'array',
            'attempts' => 'integer',
            'posted_at' => 'datetime',
        ];
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }
}
