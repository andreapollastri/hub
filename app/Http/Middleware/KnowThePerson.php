<?php

namespace App\Http\Middleware;

use App\Models\SsoProvider;
use App\Services\Sso\SsoSession;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Notes when a person was last here, and shows the door to an account that
 * was suspended, whichever way it signed in, and to a session opened with a
 * password on a Hub that has single sign-on only.
 */
class KnowThePerson
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user?->isSuspended()) {
            return $this->out($request, ['email' => self::MESSAGE]);
        }

        if ($user !== null && ! $user->isAdmin() && SsoSession::of($request) === null && SsoProvider::isTheOnlyWayIn()) {
            return $this->out($request, ['sso' => 'On this Hub people sign in with the account of their organisation.']);
        }

        $user?->touchLastActive();

        return $next($request);
    }

    /** @param array<string, string> $why */
    private function out(Request $request, array $why): Response
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return to_route('login')->withErrors($why);
    }

    public const MESSAGE = 'This account is suspended. Ask an administrator of this Hub.';
}
