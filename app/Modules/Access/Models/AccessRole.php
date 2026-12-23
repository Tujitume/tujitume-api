<?php

namespace App\Modules\Access\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A system role (organization_id null, locked) or an organization's custom role. A custom role can be switched off
 * (status inactive, Phase 10A): it then gives nothing and cannot be given; system roles are always active.
 */
class AccessRole extends Model
{
    use SoftDeletes;

    public const ACTIVE = 'active';
    public const INACTIVE = 'inactive';
    public const STATUSES = [self::ACTIVE, self::INACTIVE];

    protected $table = 'access_roles';

    protected $guarded = ['id'];

    protected $casts = ['is_system' => 'boolean'];

    /** Gives its permissions: every system role, and a custom role that is not switched off */
    public function isActive(): bool
    {
        return (bool) $this->is_system || $this->organization_id === null || ($this->status ?? self::ACTIVE) !== self::INACTIVE;
    }

    /** "active" or "inactive" as the app shows it (system roles: always active) */
    public function statusValue(): string
    {
        return $this->isActive() ? self::ACTIVE : self::INACTIVE;
    }

    public function profileFields(): HasMany
    {
        return $this->hasMany(AccessRoleProfileField::class, 'access_role_id');
    }

    public function permissions(): HasMany
    {
        return $this->hasMany(AccessRolePermission::class, 'access_role_id');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(AccessRoleAssignment::class, 'access_role_id');
    }

    /** @return array<string,string> permission => scope */
    public function permissionMap(): array
    {
        return $this->permissions->pluck('scope', 'permission')->all();
    }

    public function scopeAvailableTo($query, int $organizationId)
    {
        return $query->where(fn ($q) => $q->whereNull('organization_id')->orWhere('organization_id', $organizationId));
    }
}
