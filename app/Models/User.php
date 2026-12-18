<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/**
 * Users are never hard-deleted: delete() deactivates (soft delete), so the
 * routes, stop events, photos, locations and timesheets that reference them
 * are kept. A deactivated user can't log in and their API tokens are revoked.
 */
class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    /** Roles that use the driver app (employee is the legacy name for driver). */
    public const DRIVER_ROLES = ['driver', 'employee'];

    protected static function booted(): void
    {
        static::deleting(function (User $user) {
            if ($user->isForceDeleting()) {
                throw new \LogicException("Users are deactivated, never deleted (user #{$user->id}).");
            }
            $user->tokens()->delete();
        });
    }

    public function isDriver(): bool
    {
        return in_array($this->role, self::DRIVER_ROLES, true);
    }

    /** Deactivate: soft delete + revoke API tokens. Restore with restore(). */
    public function deactivate(): void
    {
        $this->delete();
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'delivery_partner_id', // driver app gets is_contractor only, never partner details
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'suspended_at' => 'datetime',
        'unsuspended_at' => 'datetime',
    ];

    public function suspendedByAdmin()
    {
        return $this->belongsTo(User::class, 'suspended_by');
    }

    public function suspend($reason = null)
    {
        $this->update([
            'is_suspended' => true,
            'suspended_at' => now(),
            'suspended_by' => auth()->id(),
            'suspension_reason' => $reason,
        ]);
    }

    public function unsuspend()
    {
        $this->update([
            'is_suspended' => false,
            'unsuspended_at' => now(),
        ]);
    }

    public function settings()
    {
        return $this->hasOne(UserSetting::class);
    }

    public function deliveryPartner()
    {
        return $this->belongsTo(DeliveryPartner::class);
    }

    /** Contractor drivers belong to a delivery partner and may clock on. */
    public function isContractor(): bool
    {
        return $this->delivery_partner_id !== null;
    }

    public function getIsContractorAttribute(): bool
    {
        return $this->isContractor();
    }

    public function getOrCreateSettings()
    {
        return $this->settings()->firstOrCreate([
            'user_id' => $this->id,
        ]);
    }

}
