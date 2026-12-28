<?php

namespace App\Domain\Identity\Models;

use App\Domain\Identity\Services\AccessControl;
use App\Domain\Tenancy\Models\BelongsToTenant;
use App\Domain\Tenancy\Models\Branch;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * A login that belongs to exactly one tenant. Access fields are not fillable:
 * change them through UserService and UserAccessService.
 */
class User extends Authenticatable
{
    use BelongsToTenant, HasUuids;

    protected $fillable = ['name', 'email'];

    /** There is no such column. It is set only while someone signs in, see ActiveUserProvider. */
    protected $hidden = ['password'];

    protected $attributes = ['is_active' => true, 'organization_wide_access' => false];

    /** "Remember me" is not offered, so there is no token column. */
    protected $rememberTokenName = '';

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'organization_wide_access' => 'boolean',
            'last_login_at' => 'datetime',
        ];
    }

    protected function email(): Attribute
    {
        return Attribute::set(fn (string $value) => self::normalizeEmail($value));
    }

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    public function primaryBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'user_roles');
    }

    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'user_branch_access');
    }

    public function hasPermission(string $code): bool
    {
        return app(AccessControl::class)->hasPermission($this, $code);
    }

    public function hasBranchAccess(string $branchId): bool
    {
        return app(AccessControl::class)->hasBranchAccess($this, $branchId);
    }

    public function hasOrganizationWideAccess(): bool
    {
        return app(AccessControl::class)->hasOrganizationWideAccess($this);
    }
}
