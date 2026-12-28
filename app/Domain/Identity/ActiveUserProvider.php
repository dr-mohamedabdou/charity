<?php

namespace App\Domain\Identity;

use App\Domain\Identity\Services\SignIns;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\Eloquent\Builder;

/** Inactive users can neither sign in nor continue an existing session. */
class ActiveUserProvider extends EloquentUserProvider
{
    public function __construct(Hasher $hasher, string $model, private readonly SignIns $signIns, private readonly TenantContext $context)
    {
        parent::__construct($hasher, $model);
        $this->withQuery(fn (Builder $query) => $query->where('is_active', true));
    }

    /** The password comes from where the runtime role cannot read it. */
    public function retrieveByCredentials(#[\SensitiveParameter] array $credentials): ?Authenticatable
    {
        $found = $this->context->hasTenant() ? $this->signIns->findPassword($this->context->id(), $credentials['email']) : null;
        $user = $found === null ? null : $this->retrieveById($found->user_id);

        return $user?->setRawAttributes([...$user->getAttributes(), 'password' => $found->password_hash], sync: true);
    }

    /** Never while signing in: it is a new password, which ends the user's sign-ins and would block the one being opened. */
    public function rehashPasswordIfRequired(Authenticatable $user, #[\SensitiveParameter] array $credentials, bool $force = false): void {}
}
