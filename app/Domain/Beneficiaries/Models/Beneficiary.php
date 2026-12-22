<?php

namespace App\Domain\Beneficiaries\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** A person the charity helps or may help, with or without a family. */
class Beneficiary extends ManagedRecord
{
    /** Shown and changed only with the beneficiaries.view_sensitive permission. */
    public const SENSITIVE = ['national_id', 'monthly_income', 'health_notes'];

    protected $fillable = [
        'beneficiary_code', 'full_name', 'national_id', 'gender', 'date_of_birth', 'marital_status', 'occupation',
        'employment_status', 'monthly_income', 'education_level', 'health_notes', 'address', 'city', 'district', 'notes',
    ];

    /** Hidden by default, so that serializing a beneficiary never exposes them by accident. */
    protected $hidden = ['tenant_id', ...self::SENSITIVE];

    protected function casts(): array
    {
        return [...parent::casts(), 'date_of_birth' => 'date:Y-m-d', 'monthly_income' => 'decimal:2'];
    }

    public function activeMembership(): HasOne
    {
        return $this->hasOne(FamilyMember::class)->whereNull('ended_at');
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(BeneficiaryContact::class);
    }
}
