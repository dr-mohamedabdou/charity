<?php

namespace App\Domain\SocialAssessment\Models;

use App\Domain\Identity\Contracts\BranchScoped;
use App\Domain\Tenancy\Models\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Something an organization defines for all its branches. Changing one therefore needs
 * organization-wide access. Definitions are deactivated, never deleted.
 */
abstract class Definition extends Model implements BranchScoped
{
    use BelongsToTenant, HasUuids;

    protected $hidden = ['tenant_id'];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function branchId(): ?string
    {
        return null;
    }

    public function tenantId(): string
    {
        return $this->tenant_id;
    }
}
