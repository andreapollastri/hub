<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Finds the token a request carries, not checked. Git and Composer send it as the
 * password of HTTP Basic (the user name is ignored; a token in the user name
 * with an empty password works too), npm and the API send it as a bearer token.
 */
final class TokenAuth
{
    public static function plain(Request $request): string
    {
        return (string) ($request->bearerToken() ?: $request->getPassword() ?: $request->getUser());
    }
}
