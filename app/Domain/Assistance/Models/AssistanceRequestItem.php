<?php

namespace App\Domain\Assistance\Models;

use App\Domain\Tenancy\Models\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Money, with the amount as quantity and the currency as unit, or something in kind. */
class AssistanceRequestItem extends Model
{
    use BelongsToTenant, HasUuids;

    public const MONEY = 'money';

    public const IN_KIND = 'in_kind';

    public $timestamps = false;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:2', 'estimated_unit_value' => 'decimal:2'];
    }
}
