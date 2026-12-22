<?php

namespace App\Domain\Beneficiaries\Models;

use App\Domain\Beneficiaries\ContactType;
use App\Domain\Tenancy\Models\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A way to reach a beneficiary. Several people may share one, such as a household phone. */
class BeneficiaryContact extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = ['contact_type', 'contact_value', 'is_primary', 'notes'];

    protected $hidden = ['tenant_id'];

    protected $attributes = ['is_primary' => false];

    protected function casts(): array
    {
        return ['contact_type' => ContactType::class, 'is_primary' => 'boolean'];
    }

    public function beneficiary(): BelongsTo
    {
        return $this->belongsTo(Beneficiary::class);
    }
}
