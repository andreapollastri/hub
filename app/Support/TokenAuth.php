<?php

namespace App\Support;

use App\Models\AccessToken;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Finds the user behind an access token. Git and Composer send it as the
 * password of HTTP Basic (the user name is ignored; a token in the user name
 * with an empty password works too), npm sends it as a bearer token.
 */
final class TokenAuth
{
    public static function user(Request $request): ?User
    {
        $token = AccessToken::findUsable(self::plain($request));
        $token?->touchLastUsed();

        return $token?->user;
    }

    /** What the client sent, not checked: Git also takes a deploy token here. */
    public static function plain(Request $request): string
    {
        return (string) ($request->bearerToken() ?: $request->getPassword() ?: $request->getUser());
    }
}
