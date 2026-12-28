<?php

namespace App\Support;

use App\Models\AccessToken;
use Illuminate\Http\Request;

/**
 * Finds the access token of a request. Git and Composer send it as the
 * password of HTTP Basic (the user name is ignored; a token in the user name
 * with an empty password works too), npm and the API send it as a bearer token.
 */
final class TokenAuth
{
    public static function token(Request $request): ?AccessToken
    {
        $token = AccessToken::findUsable((string) ($request->bearerToken() ?: $request->getPassword() ?: $request->getUser()));
        $token?->touchLastUsed();

        return $token;
    }
}
