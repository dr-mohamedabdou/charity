<?php

namespace App\Domain\Finance\Models;

use App\Domain\Identity\Contracts\BranchScoped;
use App\Domain\Tenancy\Models\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A closing or reopening of the books of the whole organization. Never changed; the latest one counts. */
class FinancialClosing extends Model implements BranchScoped
{
    use BelongsToTenant, HasUuids;

    public $timestamps = false;

    protected $guarded = ['*'];

    protected $hidden = ['tenant_id'];

    protected function casts(): array
    {
        return ['closed_through' => 'date:Y-m-d', 'created_at' => 'datetime'];
    }

    /** The last closed day, if any. */
    public static function closedThrough(): ?string
    {
        return self::orderByDesc('number')->first()?->closed_through?->toDateString();
    }

    public function branchId(): ?string
    {
        return null;
    }

    public function tenantId(): string
    {
        return $this->tenant_id;
    }
}
