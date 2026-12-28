<?php

namespace App\Domain\Identity;

use App\Domain\Identity\Console\CreateAdministrator;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Policies\RolePolicy;
use App\Domain\Identity\Policies\UserPolicy;
use App\Domain\Identity\Services\AccessControl;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class IdentityServiceProvider extends ServiceProvider
{
    /** Where the runtime role of the database cannot read sessions, nor the browser. They hold the secrets of sign-ins. */
    private const SESSION_DRIVERS = ['array', 'file', 'memcached', 'redis'];

    public function boot(): void
    {
        if (! in_array(config('session.driver'), self::SESSION_DRIVERS, true)) {
            throw new RuntimeException('SESSION_DRIVER must be one of: '.implode(', ', self::SESSION_DRIVERS).'. See docs/iam-architecture.md.');
        }

        Auth::provider('active-users', fn (Application $app, array $config) => $app->make(
            ActiveUserProvider::class, ['hasher' => $app['hash'], 'model' => $config['model']],
        ));

        Gate::policy(User::class, UserPolicy::class);
        Gate::policy(Role::class, RolePolicy::class);

        // Abilities containing a dot are permission codes: Gate::authorize('users.view'), or
        // Gate::authorize('beneficiaries.view', $record) to include the record's branch.
        Gate::before(function ($user, string $ability, array $arguments): ?bool {
            if (! str_contains($ability, '.')) {
                return null;
            }

            $access = app(AccessControl::class);

            return $user instanceof User && ($arguments === []
                ? $access->hasPermission($user, $ability)
                : $access->allows($user, $ability, $arguments[0]));
        });

        RateLimiter::for('login', function (Request $request): array {
            $email = is_string($request->input('email')) ? User::normalizeEmail($request->input('email')) : '';

            return [
                Limit::perMinute(5)->by('login|'.sha1("{$request->getHost()}|{$email}|{$request->ip()}")),
                Limit::perMinute(30)->by("login-ip|{$request->ip()}"),
            ];
        });

        if ($this->app->runningInConsole()) {
            $this->commands([CreateAdministrator::class]);
        }
    }
}
