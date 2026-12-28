<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Notes when a person was last here, and shows the door to an account that
 * was suspended, whichever way it signed in.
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
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return to_route('login')->withErrors(['email' => self::MESSAGE]);
        }

        $user?->touchLastActive();

        return $next($request);
    }

    public const MESSAGE = 'This account is suspended. Ask an administrator of this Hub.';
}
