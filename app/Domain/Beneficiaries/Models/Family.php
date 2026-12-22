<?php

namespace App\Domain\Beneficiaries\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

/** A household. Personal details belong to its members' beneficiary records. */
class Family extends ManagedRecord
{
    protected $fillable = ['family_code', 'name', 'address', 'city', 'district', 'notes'];

    protected $hidden = ['tenant_id'];

    public function activeMembers(): HasMany
    {
        return $this->memberships()->whereNull('ended_at');
    }
}
