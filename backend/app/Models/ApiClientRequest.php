<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApiClientRequest extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'api_client_id',
        'client_key_id',
        'method',
        'path',
        'response_status',
        'ip_address',
        'created_at',
    ];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(ApiClient::class, 'api_client_id');
    }
}
