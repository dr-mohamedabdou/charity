<?php

namespace App\Domain\Assistance\Models;

use App\Domain\Approvals\Models\ApprovalRequest;
use App\Domain\Assistance\RequestStatus;
use App\Domain\SocialAssessment\Models\AssistanceType;
use App\Domain\SocialAssessment\Models\SubjectRecord;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A request for one type of support. What it asks for is in its revisions. */
class AssistanceRequest extends SubjectRecord
{
    protected $hidden = ['tenant_id', 'family', 'beneficiary'];

    protected function casts(): array
    {
        return ['status' => RequestStatus::class];
    }

    public function assistanceType(): BelongsTo
    {
        return $this->belongsTo(AssistanceType::class);
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(AssistanceRequestRevision::class)->orderBy('revision_number');
    }

    public function latestRevision(): AssistanceRequestRevision
    {
        return $this->revisions()->reorder()->orderByDesc('revision_number')->firstOrFail();
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(ApprovalRequest::class);
    }

    public function closures(): HasMany
    {
        return $this->hasMany(RequestClosure::class)->orderBy('created_at');
    }

    public function approvedItems(): HasMany
    {
        return $this->hasMany(ApprovedItem::class);
    }
}
