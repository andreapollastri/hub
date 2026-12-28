<?php

namespace App\Http\Middleware;

use App\Services\Sso\SsoSession;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * On a Hub that asks everybody for a second factor (HUB_REQUIRE_TWO_FACTOR),
 * whoever has none finds only the page where to add one. Who came in through a
 * provider that asks for it has passed one there.
 */
class RequireTwoFactor
{
    private const ALWAYS_OPEN = ['security.*', 'passkey.*', 'password.confirm*', 'sso.*', 'logout', 'verification.*'];

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (config('hub.require_two_factor') && $request->user() !== null && ! $request->routeIs(...self::ALWAYS_OPEN) && ! $request->user()->hasStrongSignIn() && ! SsoSession::answersForTheSecondFactor($request)) {
            return to_route('security.show');
        }

        return $next($request);
    }
}
