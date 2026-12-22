<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\AccessControl;
use App\Domain\Identity\Services\SecurityLog;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/** Signs users in to the tenant whose subdomain they are on. Users of other tenants do not exist here. */
class SessionController extends Controller
{
    public function store(Request $request, SecurityLog $log): Response
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);
        $credentials['email'] = User::normalizeEmail($credentials['email']);

        if (! Auth::attempt($credentials)) {
            $log->failed('login.failed', ['ip' => $request->ip()]);

            // The same answer for an unknown email, a wrong password and an inactive user.
            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }

        $request->session()->regenerate();
        $request->user()->forceFill(['last_login_at' => now()])->save();
        $log->changed('login.succeeded', ['user_id' => $request->user()->id, 'ip' => $request->ip()]);

        return response()->noContent();
    }

    public function show(Request $request, AccessControl $access): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            ...$user->only('id', 'name', 'email'),
            'permissions' => $access->permissionCodes($user),
            'organization_wide_access' => $access->hasOrganizationWideAccess($user),
            'branch_ids' => $user->branches()->pluck('branches.id'),
        ]);
    }

    public function destroy(Request $request): Response
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }
}
