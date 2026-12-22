<?php

namespace App\Domain\SocialAssessment\Models;

/** A subject has at most one current classification in each category. The code and category are permanent. */
class BeneficiaryClassification extends Definition
{
    protected $fillable = ['code', 'category', 'name', 'description', 'is_active'];
}
