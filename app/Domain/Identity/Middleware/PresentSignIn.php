<?php

namespace App\Domain\Identity\Middleware;

use App\Domain\Identity\Services\SignIns;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Session\Middleware\AuthenticatesSessions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tells PostgreSQL who is signed in, for the transaction of this request. Ends the session if PostgreSQL does not
 * agree: signed out, expired, or a new password. The contract places it right after 'auth'.
 */
class PresentSignIn implements AuthenticatesSessions
{
    public function __construct(private readonly SignIns $signIns) {}

    public function handle(Request $request, Closure $next): Response
    {
        $secret = $request->session()->get(SignIns::SESSION_KEY);

        if (! is_string($secret) || $this->signIns->present($secret) !== $request->user()->getAuthIdentifier()) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            throw new AuthenticationException;
        }

        return $next($request);
    }
}
