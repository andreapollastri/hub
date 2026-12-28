<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Whether a person has proved who they are a short time ago, with a password,
 * a passkey or their provider: what "password.confirm" asks of a page.
 */
final class Confirmed
{
    public static function recently(Request $request): bool
    {
        return now()->timestamp - (int) $request->session()->get('auth.password_confirmed_at') <= config('auth.password_timeout');
    }
}
