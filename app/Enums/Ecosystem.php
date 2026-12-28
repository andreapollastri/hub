<?php

namespace App\Enums;

enum Ecosystem: string
{
    case Composer = 'composer';
    case Npm = 'npm';

    public function label(): string
    {
        return $this === self::Composer ? 'Composer' : 'npm';
    }

    /**
     * Whether a name can be a package of this kind. Nothing else ever
     * reaches the database, the disk or the public registry.
     */
    public function accepts(string $name): bool
    {
        if (strlen($name) > 214) {
            return false;
        }

        return match ($this) {
            self::Composer => preg_match('{^[a-z0-9]([_.-]?[a-z0-9]+)*/[a-z0-9](([_.]|-{1,2})?[a-z0-9]+)*$}D', $name) === 1,
            self::Npm => preg_match('{^(@[a-z0-9~-][a-z0-9._~-]*/)?[A-Za-z0-9~-][A-Za-z0-9._~-]*$}D', $name) === 1,
        };
    }

    /**
     * The kind of package a rule such as "spatie/*" or "@acme/*" speaks about.
     */
    public static function ofPattern(string $pattern): self
    {
        return str_starts_with($pattern, '@') || ! str_contains($pattern, '/') ? self::Npm : self::Composer;
    }
}
