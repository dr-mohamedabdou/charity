<?php

namespace App\Domain\Finance\Models;

use App\Domain\SocialAssessment\Models\Definition;

/** What income or an expense was for. The code and direction are permanent. */
class FinancialCategory extends Definition
{
    protected $fillable = ['code', 'name', 'direction', 'is_active'];
}
