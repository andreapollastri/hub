<?php

namespace App\Services\Sso;

use App\Models\Setting;

/**
 * "Single sign-on only": passwords and passkeys are for administrators alone.
 */
final class SsoSettings
{
    private const KEY = 'sso';

    public static function only(): bool
    {
        return (bool) (Setting::read(self::KEY)['only'] ?? false);
    }

    public static function setOnly(bool $only): void
    {
        Setting::write(self::KEY, ['only' => $only]);
    }
}
