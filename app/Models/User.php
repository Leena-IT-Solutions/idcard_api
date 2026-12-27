<?php

namespace App\Models;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Notifications\Notifiable;
use App\Support\PhoneNumber;

#[Fillable(['name', 'email', 'mobile', 'password', 'email_verified_at'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    protected static function booted()
    {
        static::creating(function ($user) {
            if (empty($user->email_verified_at)) {
                $user->email_verified_at = now();
            }
        });

        static::created(function ($user) {
            $user->linkUnlinkedStudents();
        });

        static::deleting(function ($user) {
            if ($user->hasRole('saas_admin')) {
                throw new \Exception('SaaS Admin accounts cannot be deleted.');
            }
        });
    }

    public function students()
    {
        return $this->hasMany(Student::class);
    }

    public function linkUnlinkedStudents(): int
    {
        $normalizedMobile = PhoneNumber::normalize($this->mobile);
        if (!$normalizedMobile) {
            return 0;
        }

        $linked = 0;

        Student::whereNull('user_id')->chunkById(200, function ($students) use (&$linked, $normalizedMobile) {
            foreach ($students as $student) {
                if (PhoneNumber::normalize($student->contact_number) === $normalizedMobile) {
                    $student->update(['user_id' => $this->id]);
                    $linked++;
                }
            }
        });

        return $linked;
    }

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
        ];
    }

    public function roles()
    {
        return new class($this->newRelatedInstance(Role::class)->newQuery(), $this, 'role_user', 'user_id', 'role_id', 'id', 'id', 'roles') extends \Illuminate\Database\Eloquent\Relations\BelongsToMany {
            public function detach($ids = null, $touch = true)
            {
                $parentRoleId = \App\Models\Role::where('slug', 'parent')->value('id');
                if ($parentRoleId) {
                    if (is_null($ids)) {
                        // If detaching all roles, keep parent role if they have it
                        $hasParent = $this->parent->roles()->where('roles.slug', 'parent')->exists();
                        if ($hasParent) {
                            $ids = $this->parent->roles()->where('roles.slug', '!=', 'parent')->pluck('roles.id')->toArray();
                        }
                    } else {
                        // Remove parent role from the IDs to detach
                        $parsed = $this->parseIds($ids);
                        $rawIds = array_is_list($parsed) ? $parsed : array_keys($parsed);
                        $ids = array_values(array_diff($rawIds, [$parentRoleId]));
                    }
                }
                return parent::detach($ids, $touch);
            }

            public function sync($ids, $detaching = true)
            {
                $parentRoleId = \App\Models\Role::where('slug', 'parent')->value('id');
                if ($parentRoleId) {
                    $hasParent = $this->parent->roles()->where('roles.slug', 'parent')->exists();
                    if ($hasParent) {
                        $parsed = $this->parseIds($ids);
                        if (!isset($parsed[$parentRoleId])) {
                            $parsed[$parentRoleId] = [];
                        }
                        $ids = $parsed;
                    }
                }
                return parent::sync($ids, $detaching);
            }
        };
    }

    public function hasRole(string $role): bool
    {
        return $this->roles()->where('roles.slug', $role)->exists();
    }

    public function hasAnyRole(array $roles): bool
    {
        return $this->roles()->whereIn('roles.slug', $roles)->exists();
    }

    public function assignRole(string $role): void
    {
        $roleModel = Role::where('slug', $role)->first();
        if ($roleModel) {
            $this->roles()->syncWithoutDetaching($roleModel->id);
        }
    }

    public function printingPresses()
    {
        return $this->belongsToMany(PrintingPress::class, 'printing_press_users', 'user_id', 'printing_press_id')
            ->withPivot(['id', 'role'])
            ->withTimestamps();
    }

    public function activePrintingPresses()
    {
        return $this->printingPresses()->where('printing_presses.status', PrintingPress::STATUS_ACTIVE);
    }

    public function primaryPrintingPress(): ?PrintingPress
    {
        return $this->printingPresses()
            ->orderByRaw("CASE WHEN printing_press_users.role = 'owner' THEN 0 ELSE 1 END")
            ->orderBy('printing_presses.id', 'asc')
            ->first();
    }

    public function activePrintingPress(): ?PrintingPress
    {
        return $this->activePrintingPresses()
            ->orderByRaw("CASE WHEN printing_press_users.role = 'owner' THEN 0 ELSE 1 END")
            ->orderBy('printing_presses.id', 'asc')
            ->first();
    }

    /**
     * All organization (school) IDs this user can access across direct roles and active printing press links.
     *
     * @return array<int>
     */
    public function accessibleSchoolIds(): array
    {
        if ($this->hasRole('saas_admin')) {
            return School::orderBy('name', 'asc')->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        $directIds = SchoolUserRole::where('user_id', $this->id)
            ->pluck('school_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $activePressIds = $this->activePrintingPresses()->pluck('printing_presses.id')->all();

        $pressOrgIds = [];
        if (! empty($activePressIds)) {
            $pressOrgIds = OrganizationPress::whereIn('printing_press_id', $activePressIds)
                ->where('status', OrganizationPress::STATUS_ACTIVE)
                ->pluck('school_id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        $merged = array_values(array_unique(array_merge($directIds, $pressOrgIds)));
        if (empty($merged)) {
            return [];
        }

        return School::whereIn('id', $merged)
            ->orderBy('name', 'asc')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function schools()
    {
        return School::whereIn('id', $this->accessibleSchoolIds())->orderBy('name', 'asc');
    }

    public function isDirectOrgAdmin(?int $schoolId): bool
    {
        if (! $schoolId) {
            return false;
        }

        if ($this->hasRole('saas_admin')) {
            return true;
        }

        return SchoolUserRole::where('user_id', $this->id)
            ->where('school_id', $schoolId)
            ->whereHas('role', fn ($q) => $q->where('slug', 'school_admin'))
            ->exists();
    }

    public function activeManagingPressForOrg(?int $schoolId): ?PrintingPress
    {
        if (! $schoolId) {
            return null;
        }

        $activePressIds = $this->activePrintingPresses()->pluck('printing_presses.id')->all();
        if (empty($activePressIds)) {
            return null;
        }

        $link = OrganizationPress::where('school_id', $schoolId)
            ->whereIn('printing_press_id', $activePressIds)
            ->where('status', OrganizationPress::STATUS_ACTIVE)
            ->orderBy('id', 'asc')
            ->first();

        return $link?->press;
    }

    /**
     * Returns the PrintingPress when the user is acting on the organization via a press link
     * (and is not a direct member/admin of that organization).
     */
    public function actingPressForOrg(?int $schoolId): ?PrintingPress
    {
        if (! $schoolId) {
            return null;
        }

        $hasDirectOrgMembership = SchoolUserRole::where('user_id', $this->id)
            ->where('school_id', $schoolId)
            ->exists();

        if ($hasDirectOrgMembership) {
            return null;
        }

        return $this->activeManagingPressForOrg($schoolId);
    }

    public function canManageOrgOperations(?int $schoolId): bool
    {
        if (! $schoolId) {
            return false;
        }

        return $this->isDirectOrgAdmin($schoolId) || $this->activeManagingPressForOrg($schoolId) !== null;
    }

    public function canAccessOrgMembersOrExports(?int $schoolId): bool
    {
        if (! $schoolId) {
            return false;
        }

        if ($this->canManageOrgOperations($schoolId)) {
            return true;
        }

        return SchoolUserRole::where('user_id', $this->id)
            ->where('school_id', $schoolId)
            ->whereHas('role', fn ($q) => $q->whereIn('slug', ['school_admin', 'teacher']))
            ->exists();
    }
}
