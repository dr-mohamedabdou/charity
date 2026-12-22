<?php

namespace App\Domain\SocialAssessment\Models;

use App\Domain\SocialAssessment\CriterionType;
use App\Domain\Tenancy\Models\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The answer to one criterion in one assessment, tied to the version that was asked. */
class AssessmentValue extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['*'];

    protected $hidden = ['tenant_id'];

    protected function casts(): array
    {
        return [
            'data_type' => CriterionType::class,
            'value_number' => 'decimal:2',
            'value_boolean' => 'boolean',
            'points' => 'decimal:2',
        ];
    }

    public function criterion(): BelongsTo
    {
        return $this->belongsTo(AssessmentCriterion::class, 'assessment_criterion_id');
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(AssessmentCriterionVersion::class, 'criterion_version_id');
    }

    public function answer(): string|bool|null
    {
        return $this->getAttribute($this->data_type->column());
    }
}
