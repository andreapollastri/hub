<?php

namespace App\Http\Middleware;

use App\Models\AccessToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs a request to the API in with an access token that was made for it.
 *
 * Tokens made without the API are refused: they sit in the keychains and the
 * scripts of people who never meant to give the rest away.
 */
class AuthenticateApiToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = AccessToken::findUsable((string) $request->bearerToken());

        if ($token === null) {
            return response()->json(['message' => 'Send an access token: "Authorization: Bearer hub_pat_…".'], 401, ['WWW-Authenticate' => 'Bearer realm="Hub"']);
        }

        if (! $token->api) {
            return response()->json(['message' => 'This access token is for Git and packages. Create one that can use the API too, in Settings › Access tokens.'], 403);
        }

        $token->touchLastUsed();
        Auth::setUser($token->user);

        return $next($request);
    }
}
