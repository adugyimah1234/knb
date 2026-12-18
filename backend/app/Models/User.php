<?php

namespace App\Models;

use Laravel\Sanctum\HasApiTokens;
// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    protected static function booted(): void
    {
        static::created(fn (User $user) => $user->syncDefaultRole());
        static::updated(function (User $user) {
            if ($user->wasChanged('role')) {
                $user->syncDefaultRole($user->getPrevious()['role'] ?? null);
            }
        });
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'phone',
        'role',
        'is_active',
        'start_date',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'start_date' => 'date',
        ];
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'user_role')
            ->withPivot(['granted_by', 'expires_at']);
    }

    public function employeeProfile(): HasOne
    {
        return $this->hasOne(EmployeeProfile::class);
    }

    public function attendanceRecords(): HasMany
    {
        return $this->hasMany(AttendanceRecord::class);
    }

    public function shiftAssignments(): HasMany
    {
        return $this->hasMany(ShiftAssignment::class);
    }

    public function leaveRequests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class);
    }

    public function hasPermission(string $slug): bool
    {
        $permission = Permission::query()
            ->where('slug', $slug)
            ->whereHas('module', fn ($query) => $query->where('is_enabled', true))
            ->first();

        if (! $permission) {
            return false;
        }

        if ($this->role === 'admin') {
            return true;
        }

        return $this->roles()
            ->where(function ($query) {
                $query->whereNull('user_role.expires_at')
                    ->orWhere('user_role.expires_at', '>', now());
            })
            ->whereHas('permissions', fn ($query) => $query->whereKey($permission->id))
            ->exists();
    }

    private function syncDefaultRole(?string $previousRole = null): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('roles')) {
            return;
        }

        $role = Role::where('slug', $this->role)->first();
        if ($role) {
            if ($previousRole !== null && $previousRole !== $this->role) {
                $previousDefaultRole = Role::where('slug', $previousRole)->first();
                if ($previousDefaultRole) {
                    $this->roles()->detach($previousDefaultRole->id);
                }
            }

            $this->roles()->syncWithoutDetaching([$role->id]);
        }
    }
}
