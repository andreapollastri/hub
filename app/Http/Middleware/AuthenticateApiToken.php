<?php

namespace App\Http\Middleware;

use App\Enums\TokenAccess;
use App\Models\AccessToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs a request of the API in with "Authorization: Bearer hub_pat_…": the
 * tokens Git uses, when their level opens the API too.
 */
class AuthenticateApiToken
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $token = AccessToken::findUsable((string) $request->bearerToken());

        if ($token === null) {
            return response()->json(['message' => 'Send a valid access token: Authorization: Bearer hub_pat_…'], 401, ['WWW-Authenticate' => 'Bearer realm="Hub"']);
        }

        if ($token->access === TokenAccess::Packages) {
            return response()->json(['message' => 'This token installs packages only. Create one for "Git and API" at '.route('tokens.index')], 403);
        }

        if (! $token->access->opensApi()) {
            return response()->json(['message' => 'This token opens Git and packages only. Create one for "Git and API" at '.route('tokens.index')], 403);
        }

        $token->touchLastUsed();
        Auth::setUser($token->user);

        return $next($request);
    }
}
