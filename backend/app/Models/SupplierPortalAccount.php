<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

class SupplierPortalAccount extends Authenticatable
{
    use HasApiTokens;

    protected $fillable = [
        'supplier_id',
        'name',
        'email',
        'password',
        'is_active',
        'invitation_token_hash',
        'invitation_expires_at',
        'last_login_at',
    ];

    protected $hidden = [
        'password',
        'invitation_token_hash',
    ];

    protected $appends = ['is_activated'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_active' => 'boolean',
            'invitation_expires_at' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function getIsActivatedAttribute(): bool
    {
        return $this->password !== null;
    }
}
