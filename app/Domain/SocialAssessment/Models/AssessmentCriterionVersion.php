<?php

namespace App\Domain\SocialAssessment\Models;

use App\Domain\SocialAssessment\CriterionType;
use App\Domain\Tenancy\Models\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Assessments point to the exact version they used. PostgreSQL refuses changes. */
class AssessmentCriterionVersion extends Model
{
    use BelongsToTenant, HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected $hidden = ['tenant_id'];

    protected function casts(): array
    {
        return [
            'data_type' => CriterionType::class,
            'options' => 'array',
            'is_required' => 'boolean',
            'weight' => 'decimal:2',
            'points_if_yes' => 'decimal:2',
            'points_if_no' => 'decimal:2',
        ];
    }

    /** @return list<string> */
    public function optionCodes(): array
    {
        return array_column($this->options ?? [], 'code');
    }

    /** The points an answer earns, or null if this criterion is not scored. */
    public function pointsFor(string|bool|null $answer): string|int|float|null
    {
        return match (true) {
            $this->weight === null => null,
            $this->data_type === CriterionType::Boolean => $answer ? $this->points_if_yes : $this->points_if_no,
            default => array_column($this->options, 'points', 'code')[$answer],
        };
    }
}
