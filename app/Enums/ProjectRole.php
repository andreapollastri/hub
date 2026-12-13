<?php

namespace App\Enums;

enum ProjectRole: string
{
    case Owner = 'owner';
    case Maintainer = 'maintainer';
    case Developer = 'developer';
    case Reporter = 'reporter';

    /**
     * May push commits and edit files.
     */
    public function canWrite(): bool
    {
        return $this !== self::Reporter;
    }

    /**
     * May create repositories and change project settings.
     */
    public function canManage(): bool
    {
        return $this === self::Owner || $this === self::Maintainer;
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
