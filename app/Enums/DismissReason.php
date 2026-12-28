<?php

namespace App\Enums;

/**
 * Why a finding does not count.
 */
enum DismissReason: string
{
    case Revoked = 'revoked';
    case False = 'false';
    case Accepted = 'accepted';

    public function label(): string
    {
        return match ($this) {
            self::Revoked => 'Revoked: it opens nothing any more',
            self::False => 'Not a problem',
            self::Accepted => 'A risk we take',
        };
    }
}
