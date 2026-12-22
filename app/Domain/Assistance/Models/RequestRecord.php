<?php

namespace App\Domain\Assistance\Models;

use App\Domain\Identity\Contracts\BranchScoped;
use App\Domain\Tenancy\Models\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Something done for a request. Like the request, it is reached through the subject's present branch. */
abstract class RequestRecord extends Model implements BranchScoped
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['*'];

    public function request(): BelongsTo
    {
        return $this->belongsTo(AssistanceRequest::class, 'assistance_request_id');
    }

    public function branchId(): ?string
    {
        return $this->request->branchId();
    }

    public function tenantId(): string
    {
        return $this->tenant_id;
    }
}
