<?php

namespace App\Enums;

/**
 * What a provider can say about a person: whether they look after this Hub.
 * What they do in each project is decided in Hub. The values are the ones
 * that go in SSO_OIDC_ROLE_MAP.
 */
enum SsoRole: string
{
    case Admin = 'admin';
    case Member = 'member';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Administrator',
            self::Member => 'Not an administrator',
        };
    }
}
