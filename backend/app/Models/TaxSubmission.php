<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaxSubmission extends Model
{
    protected $fillable = [
        'sale_id',
        'provider',
        'document_type',
        'document_number',
        'payload',
        'provider_response',
        'status',
        'attempt_count',
        'submitted_at',
        'error',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'provider_response' => 'array',
            'submitted_at' => 'datetime',
        ];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }
}
