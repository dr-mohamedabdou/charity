<?php

namespace App\Domain\Finance\Models;

use App\Domain\Tenancy\Models\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** The day from which deliveries of money are paid from accounts. One per organization, and never changed. */
class FinancialSetup extends Model
{
    use BelongsToTenant, HasUuids;

    public $timestamps = false;

    protected $guarded = ['*'];

    protected $hidden = ['tenant_id', 'assistance_direction', 'refund_direction'];

    protected function casts(): array
    {
        return ['starts_on' => 'date:Y-m-d', 'created_at' => 'datetime'];
    }

    /** The books stay closed at least through this day. */
    public function lastDayBefore(): string
    {
        return $this->starts_on->copy()->subDay()->toDateString();
    }
}
