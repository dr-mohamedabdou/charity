<?php

namespace App\Domain\Approvals\Models;

use App\Domain\SocialAssessment\Models\AssistanceType;
use App\Domain\SocialAssessment\Models\Definition;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Who approves requests for one type of support or, without a type, for all others. */
class ApprovalWorkflow extends Definition
{
    protected $guarded = ['*'];

    public function assistanceType(): BelongsTo
    {
        return $this->belongsTo(AssistanceType::class);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(ApprovalWorkflowVersion::class)->orderByDesc('version');
    }

    public function publishedVersion(): ?ApprovalWorkflowVersion
    {
        return $this->versions()->whereNotNull('published_at')->first();
    }
}
