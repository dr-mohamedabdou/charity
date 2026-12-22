<?php

namespace App\Domain\SocialAssessment;

use App\Domain\Beneficiaries\Models\Family;
use App\Domain\Beneficiaries\Models\ManagedRecord;

/** Whom a criterion or type of support is meant for. */
enum SubjectType: string
{
    case Family = 'family';
    case Individual = 'individual';
    case Both = 'both';

    public static function of(ManagedRecord $subject): self
    {
        return $subject instanceof Family ? self::Family : self::Individual;
    }

    public function accepts(ManagedRecord $subject): bool
    {
        return $this === self::Both || $this === self::of($subject);
    }
}
