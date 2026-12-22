<?php

namespace App\Domain\Finance\Models;

use App\Domain\Assistance\Quantity;
use App\Domain\Finance\AccountType;
use App\Domain\Finance\Services\AccountService;
use App\Domain\Identity\Contracts\LimitedAccess;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\AccessControl;
use App\Domain\Tenancy\Models\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/** A cashbox, bank account or e-wallet of a branch or, without one, of the whole organization. */
class FinancialAccount extends Model implements LimitedAccess
{
    use BelongsToTenant, HasUuids;

    public const VIEW = 'financial_accounts.view';

    /** Reaches every account in the user's branches without being assigned to it. */
    private const OVERSEE = 'financial_accounts.oversee';

    protected $guarded = ['*'];

    protected $hidden = ['tenant_id', 'account_number'];

    protected $attributes = ['allows_overdraft' => false, 'is_active' => true];

    protected function casts(): array
    {
        return ['type' => AccountType::class, 'allows_overdraft' => 'boolean', 'is_active' => 'boolean'];
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(AccountAssignment::class)->orderBy('created_at');
    }

    public function events(): HasMany
    {
        return $this->hasMany(AccountEvent::class)->orderBy('created_at');
    }

    /**
     * Branch access is not enough: the user must be assigned to the account, oversee accounts, or be
     * managing it. Whoever manages accounts can see them, but not what they hold.
     */
    public function scopeOpenTo(Builder $query, User $user, string $permission, AccessControl $access): void
    {
        $manages = $permission === AccountService::MANAGE
            || ($permission === self::VIEW && $access->hasPermission($user, AccountService::MANAGE));

        if (! $manages && ! $access->hasPermission($user, self::OVERSEE)) {
            $query->whereHas('assignments', fn (Builder $assignment) => $assignment->where('user_id', $user->id)->whereNull('ended_at'));
        }
    }

    public function admits(User $user, string $permission, AccessControl $access): bool
    {
        return self::whereKey($this->id)->openTo($user, $permission, $access)->exists()
            // One that is about to be created.
            || (! $this->exists && $permission === AccountService::MANAGE);
    }

    /** Everything posted, in hundredths. */
    public function balance(): int
    {
        return Quantity::hundredths(DB::table('financial_movements')->where('financial_account_id', $this->id)->sum('change'));
    }

    public function branchId(): ?string
    {
        return $this->branch_id;
    }

    public function tenantId(): string
    {
        return $this->tenant_id;
    }
}
