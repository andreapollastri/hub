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

    public function description(): string
    {
        return match ($this) {
            self::Owner => 'Everything, and the project itself: its members, its name, its rules.',
            self::Maintainer => 'Creates repositories, sets secrets, webhooks and deploy tokens.',
            self::Developer => 'Pushes, edits in the browser, runs pipelines.',
            self::Reporter => 'Reads: browses, clones, downloads.',
        };
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /** For a sentence: "an owner", "a developer". */
    public function withArticle(): string
    {
        return ($this === self::Owner ? 'an ' : 'a ').$this->value;
    }
}
