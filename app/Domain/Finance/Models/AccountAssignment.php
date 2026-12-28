<?php

namespace App\Domain\Finance\Models;

use App\Domain\Tenancy\Models\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Someone who may use an account, until it is ended. */
class AccountAssignment extends Model
{
    use BelongsToTenant, HasUuids;

    public $timestamps = false;

    protected $table = 'financial_account_assignments';

    protected $guarded = ['*'];

    protected $hidden = ['tenant_id', 'account'];

    protected function casts(): array
    {
        return ['is_custodian' => 'boolean', 'created_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class, 'financial_account_id');
    }
}
