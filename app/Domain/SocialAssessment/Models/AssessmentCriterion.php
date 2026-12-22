<?php

namespace App\Domain\SocialAssessment\Models;

use App\Domain\SocialAssessment\SubjectType;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Query\Builder as QueryBuilder;

/** A question asked in assessments. What it asks and how it scores is in its versions. */
class AssessmentCriterion extends Definition
{
    protected $table = 'assessment_criteria';

    protected $fillable = ['code', 'applies_to', 'is_active'];

    protected $attributes = ['applies_to' => 'both', 'is_active' => true];

    protected function casts(): array
    {
        return [...parent::casts(), 'applies_to' => SubjectType::class];
    }

    public function versions(): HasMany
    {
        return $this->hasMany(AssessmentCriterionVersion::class);
    }

    /** The version that new assessments use. */
    public function currentVersion(): HasOne
    {
        // Not ofMany(), which needs max(uuid); PostgreSQL 16 has none.
        return $this->hasOne(AssessmentCriterionVersion::class)->whereNotExists(fn (QueryBuilder $newer) => $newer
            ->from('assessment_criterion_versions as newer')
            ->whereColumn('newer.tenant_id', 'assessment_criterion_versions.tenant_id')
            ->whereColumn('newer.assessment_criterion_id', 'assessment_criterion_versions.assessment_criterion_id')
            ->whereColumn('newer.version', '>', 'assessment_criterion_versions.version'));
    }
}
