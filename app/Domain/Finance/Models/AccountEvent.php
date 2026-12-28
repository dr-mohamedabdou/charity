<?php

namespace App\Domain\Finance\Models;

use App\Domain\Tenancy\Models\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** What happened to an account itself, and why. Never changed. */
class AccountEvent extends Model
{
    use BelongsToTenant, HasUuids;

    public $timestamps = false;

    protected $table = 'financial_account_events';

    protected $guarded = ['*'];

    protected $hidden = ['tenant_id'];

    protected function casts(): array
    {
        return ['changes' => 'array', 'created_at' => 'datetime'];
    }
}
