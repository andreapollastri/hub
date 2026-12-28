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
        $token = AccessToken::findUsable((string) ($request->bearerToken() ?: $request->getPassword() ?: $request->getUser()));

        if ($token === null) {
            return null;
        }

        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subMinute())) {
            $token->forceFill(['last_used_at' => now()])->save();
        }

        return $token->user;
    }
}
