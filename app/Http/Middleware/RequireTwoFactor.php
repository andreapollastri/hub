<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * On a Hub that asks everybody for a second factor (HUB_REQUIRE_TWO_FACTOR),
 * whoever has none finds only the page where to add one.
 */
class RequireTwoFactor
{
    private const ALWAYS_OPEN = ['security.*', 'passkey.*', 'password.confirm*', 'logout', 'verification.*'];

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (config('hub.require_two_factor') && $request->user() !== null && ! $request->routeIs(...self::ALWAYS_OPEN) && ! $request->user()->hasStrongSignIn()) {
            return to_route('security.show');
        }

        return $next($request);
    }
}
