<?php

namespace App\Domain\SocialAssessment\Models;

use App\Domain\SocialAssessment\SubjectType;

/** A kind of support that eligibility is decided for. The code is permanent. */
class AssistanceType extends Definition
{
    protected $fillable = ['code', 'name', 'description', 'applies_to', 'is_active'];

    protected $attributes = ['applies_to' => 'both', 'is_active' => true];

    protected function casts(): array
    {
        return [...parent::casts(), 'applies_to' => SubjectType::class];
    }
}
