<?php

namespace App\Domain\SocialAssessment;

enum EligibilityStatus: string
{
    case Eligible = 'eligible';
    case Ineligible = 'ineligible';
    case Suspended = 'suspended';
}
