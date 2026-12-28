<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\AccessControl;
use App\Domain\Identity\Services\SecurityLog;
use App\Domain\Identity\Services\SignIns;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/** Signs users in to the tenant whose subdomain they are on. Users of other tenants do not exist here. */
class SessionController extends Controller
{
    public function store(Request $request, SignIns $signIns, SecurityLog $log): Response
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);
        $credentials['email'] = User::normalizeEmail($credentials['email']);

        $earlier = $request->session()->get(SignIns::SESSION_KEY);
        $secret = null;
        $open = function (User $user) use ($signIns, &$secret): bool {
            $secret = $signIns->open($user);

            return $secret !== null;
        };

        if (! Auth::attemptWhen($credentials, $open)) {
            $log->failed('login.failed', ['ip' => $request->ip()]);

            // The same answer for an unknown email, a wrong password and an inactive user.
            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }

        if (is_string($earlier)) {
            $signIns->end($earlier);
        }

        $request->session()->regenerate();
        $request->session()->put(SignIns::SESSION_KEY, $secret);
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

    public function destroy(Request $request, SignIns $signIns): Response
    {
        $signIns->end($request->session()->get(SignIns::SESSION_KEY));
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }
}
