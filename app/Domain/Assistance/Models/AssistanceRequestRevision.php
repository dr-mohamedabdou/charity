<?php

namespace App\Domain\Assistance\Models;

use App\Domain\Tenancy\Models\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** What was asked, each time it was submitted. PostgreSQL refuses changes after submission. */
class AssistanceRequestRevision extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['submitted_at' => 'datetime'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(AssistanceRequestItem::class, 'revision_id')->orderBy('line_number');
    }
}
