<?php

namespace App\Domain\Assistance\Models;

use App\Domain\Tenancy\Models\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** What was given back from an allocation, each time. Never changed. */
class AllocationRelease extends Model
{
    use BelongsToTenant, HasUuids;

    /** Shown only with a permission that needs it. */
    public const SENSITIVE = ['reason'];

    public $timestamps = false;

    protected $table = 'assistance_allocation_releases';

    protected $guarded = ['*'];

    protected $visible = ['quantity', 'released_by_user_id', 'created_at'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:2', 'created_at' => 'datetime'];
    }
}
