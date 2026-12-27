<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PrintingPress extends Model
{
    use HasFactory;

    public const STATUS_ACTIVE = 'active';
    public const STATUS_SUSPENDED = 'suspended';

    protected $fillable = [
        'name',
        'invite_code',
        'owner_user_id',
        'mobile',
        'email',
        'gstin',
        'address',
        'city',
        'state',
        'logo_path',
        'status',
        'verified_at',
    ];

    protected function casts(): array
    {
        return [
            'verified_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (PrintingPress $press) {
            if (empty($press->invite_code)) {
                $press->invite_code = static::generateUniqueInviteCode();
            }
            if (empty($press->status)) {
                $press->status = self::STATUS_ACTIVE;
            }
            if (! empty($press->gstin)) {
                $press->gstin = strtoupper(trim($press->gstin));
            }
        });
    }

    public static function generateUniqueInviteCode(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

        do {
            $suffix = '';
            for ($i = 0; $i < 6; $i++) {
                $suffix .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $code = 'PRS-' . $suffix;
        } while (static::where('invite_code', $code)->exists());

        return $code;
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function isVerified(): bool
    {
        return $this->verified_at !== null;
    }

    public function getInviteUrlAttribute(): string
    {
        return url('/register?press=' . urlencode($this->invite_code));
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function pressUsers(): HasMany
    {
        return $this->hasMany(PrintingPressUser::class, 'printing_press_id');
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'printing_press_users', 'printing_press_id', 'user_id')
            ->withPivot(['id', 'role'])
            ->withTimestamps();
    }

    public function organizationLinks(): HasMany
    {
        return $this->hasMany(OrganizationPress::class, 'printing_press_id');
    }

    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(School::class, 'organization_press', 'printing_press_id', 'school_id')
            ->withPivot(['id', 'linked_via', 'status', 'created_by', 'revoked_by', 'revoked_at'])
            ->withTimestamps();
    }

    public function activeOrganizations(): BelongsToMany
    {
        return $this->organizations()->wherePivot('status', OrganizationPress::STATUS_ACTIVE);
    }

    public function exports(): HasMany
    {
        return $this->hasMany(Export::class, 'printing_press_id');
    }
}
