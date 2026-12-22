<?php

namespace App\Domain\Identity;

use App\Domain\Identity\Console\CreateAdministrator;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Policies\RolePolicy;
use App\Domain\Identity\Policies\UserPolicy;
use App\Domain\Identity\Services\AccessControl;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class IdentityServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Inactive users can neither sign in nor continue an existing session.
        Auth::provider('active-users', fn (Application $app, array $config) => (new EloquentUserProvider($app['hash'], $config['model']))
            ->withQuery(fn (Builder $query) => $query->where('is_active', true)));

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
