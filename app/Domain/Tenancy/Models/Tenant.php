<?php

namespace App\Domain\Tenancy\Models;

use App\Domain\Tenancy\TenantStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One independent charity. The runtime role can only read the current tenant's row;
 * tenants are created and changed through the owner connection.
 */
class Tenant extends Model
{
    use HasUuids;

    protected $fillable = [
        'name',
        'slug',
        'legal_name',
        'registration_number',
        'email',
        'phone',
        'address',
        'logo_path',
        'status',
        'timezone',
        'locale',
        'currency_code',
    ];

    /** Contact and registration details are left out of JSON unless asked for. */
    protected $visible = ['id', 'name', 'slug', 'logo_path', 'status', 'timezone', 'locale', 'currency_code'];

    /** Mirrors the column defaults, so a new model matches its stored row. */
    protected $attributes = [
        'status' => 'active',
        'timezone' => 'Africa/Cairo',
        'locale' => 'ar',
        'currency_code' => 'EGP',
    ];

    protected function casts(): array
    {
        return ['status' => TenantStatus::class];
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    public function settings(): HasMany
    {
        return $this->hasMany(TenantSetting::class);
    }

    public function isActive(): bool
    {
        return $this->status === TenantStatus::Active;
    }
}
