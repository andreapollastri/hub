<?php

namespace App\Enums;

/**
 * Where a problem of security comes from.
 */
enum FindingKind: string
{
    case Secret = 'secret';
    case Dependency = 'dependency';
    case Code = 'code';

    public function label(): string
    {
        return match ($this) {
            self::Secret => 'Secrets',
            self::Dependency => 'Dependencies',
            self::Code => 'Code',
        };
    }
}
