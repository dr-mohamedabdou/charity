<?php

namespace App\Domain\Identity\Services;

use App\Domain\Identity\Models\User;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Proves to PostgreSQL who is signed in. Each sign-in has a random secret, which only the server-side session keeps;
 * the database has its hash. People are signed in with a role of its own, because the runtime role must not be able to.
 */
class SignIns
{
    public const SESSION_KEY = 'sign_in';

    private const CONNECTION = 'pgsql_auth';

    /** The ID and password hash of an active user. */
    public function findPassword(string $tenantId, string $email): ?object
    {
        return $this->asAuth($tenantId, fn (Connection $auth) => $auth->selectOne('select * from find_password(?)', [$email]));
    }

    /**
     * Returns the secret, or null if the password on the model is no longer the user's. It commits by itself, so
     * nothing in the transaction of the request may have changed this user: the two would wait for each other.
     */
    public function open(User $user): ?string
    {
        $secret = bin2hex(random_bytes(32));
        $isOpen = $this->asAuth($user->tenant_id, fn (Connection $auth) => $auth->scalar(
            "select open_sign_in(?, ?, decode(?, 'hex'))", [$user->id, $user->getAuthPassword(), hash('sha256', $secret)],
        ));

        return $isOpen ? $secret : null;
    }

    /** For the rest of the present transaction. Returns the ID of the user whose sign-in it is, if it is still open. */
    public function present(string $secret): ?string
    {
        // As a value, never as part of the statement, which others can see in pg_stat_activity.
        DB::select("select set_config('app.sign_in', ?, true)", [$secret]);

        return DB::scalar('select current_actor()');
    }

    public function end(string $secret): void
    {
        $this->present($secret);
        DB::select('select end_sign_in()');
    }

    /**
     * Of a new user, or another one for a user who has one, which ends their other sign-ins. PostgreSQL checks whether
     * the person who is signed in may do this. A new user needs their branches first.
     */
    public function setPassword(User $user, #[\SensitiveParameter] string $password): void
    {
        DB::select('select set_password(?, ?)', [$user->id, Hash::make($password)]);
    }

    private function asAuth(string $tenantId, Closure $callback): mixed
    {
        return DB::connection(self::CONNECTION)->transaction(function (Connection $auth) use ($tenantId, $callback) {
            $auth->select("select set_config('app.current_tenant_id', ?, true)", [$tenantId]);

            return $callback($auth);
        });
    }
}
