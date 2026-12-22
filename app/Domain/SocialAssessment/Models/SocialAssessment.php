<?php

namespace App\Domain\SocialAssessment\Models;

use App\Domain\SocialAssessment\AssessmentStatus;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Change it only through SocialAssessmentService. PostgreSQL refuses changes once it is not a draft. */
class SocialAssessment extends SubjectRecord
{
    /** Shown and changed only with social_assessments.view_sensitive, as are the answers. */
    public const SENSITIVE = ['observations', 'results', 'notes', 'total_score'];

    protected $hidden = ['tenant_id', 'family', 'beneficiary', ...self::SENSITIVE];

    protected $attributes = ['status' => 'draft'];

    protected function casts(): array
    {
        return [
            'status' => AssessmentStatus::class,
            'assessment_date' => 'date:Y-m-d',
            'total_score' => 'decimal:2',
            'completed_at' => 'datetime',
        ];
    }

    /** One for each criterion that applied when the draft was started, answered or not. */
    public function values(): HasMany
    {
        return $this->hasMany(AssessmentValue::class);
    }

    /** Later assessments that replace this one: at most one that is not cancelled. */
    public function corrections(): HasMany
    {
        return $this->hasMany(self::class, 'corrects_assessment_id');
    }
}
