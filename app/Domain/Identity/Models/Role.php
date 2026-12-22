<?php

namespace App\Domain\Identity\Models;

use App\Domain\Tenancy\Models\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** A tenant's own named set of permissions. PostgreSQL stops the runtime role changing system roles. */
class Role extends Model
{
    use BelongsToTenant, HasUuids;

    /** The system role given to a tenant's first administrator. */
    public const ADMINISTRATOR = 'organization-administrator';

    protected $fillable = ['name', 'code', 'description', 'is_active'];

    protected $attributes = ['is_system' => false, 'is_active' => true];

    protected function casts(): array
    {
        return ['is_system' => 'boolean', 'is_active' => 'boolean'];
    }

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'role_permissions');
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_roles');
    }
}
