<?php

namespace App\Domain\SocialAssessment;

enum AssessmentStatus: string
{
    case Draft = 'draft';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
}
