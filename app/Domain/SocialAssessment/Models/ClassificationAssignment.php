<?php

namespace App\Domain\SocialAssessment\Models;

/** Current while effective_to is null. PostgreSQL refuses changes after that. */
class ClassificationAssignment extends SubjectRecord
{
    protected $table = 'beneficiary_classification_assignments';

    protected $hidden = ['tenant_id', 'family', 'beneficiary'];

    protected function casts(): array
    {
        return ['effective_from' => 'date:Y-m-d', 'effective_to' => 'date:Y-m-d'];
    }
}
