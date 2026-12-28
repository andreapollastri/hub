<?php

namespace App\Enums;

/**
 * What an access token opens. Each level opens what the ones before it do,
 * and none opens more than the role of its owner in a project.
 */
enum TokenAccess: string
{
    case Packages = 'packages';
    case Read = 'read';
    case Git = 'git';
    case Api = 'api';
    case Full = 'full';

    public function label(): string
    {
        return match ($this) {
            self::Packages => 'Packages only',
            self::Read => 'Read only',
            self::Git => 'Git',
            self::Api => 'Git and API',
            self::Full => 'Everything',
        };
    }

    public function purpose(): string
    {
        return match ($this) {
            self::Packages => 'A machine that installs packages, and never sees the code',
            self::Read => 'A server or a script that only takes code and packages',
            self::Git => 'Git on your computer',
            self::Api => 'A tool that uses the API too, like Studio or Cipi',
            self::Full => 'A script that manages projects, people or the server',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Packages => 'Composer and npm: install, all the packages or the ones you name. It does not open Git.',
            self::Read => 'Clone, fetch, and install packages. It cannot push or publish.',
            self::Git => 'Clone, fetch and push. Composer and npm: install and publish.',
            self::Api => 'All of the above, and the API: what you do in your projects with the browser, without the browser.',
            self::Full => 'All of the above, and what the pages ask your password for: the people of a project, its settings, deleting it. For an administrator, the whole server too.',
        };
    }

    public function canPush(): bool
    {
        return in_array($this, [self::Git, self::Api, self::Full], true);
    }

    public function opensGit(): bool
    {
        return $this !== self::Packages;
    }

    public function opensApi(): bool
    {
        return $this === self::Api || $this === self::Full;
    }

    /** Whether it is for everyday work: it does nothing that the pages ask the password for, and an administrator is not one with it. */
    public function isEveryday(): bool
    {
        return $this !== self::Full;
    }

    /**
     * @return list<array{value: string, label: string, purpose: string, description: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $access) => [
            'value' => $access->value,
            'label' => $access->label(),
            'purpose' => $access->purpose(),
            'description' => $access->description(),
        ], [self::Git, self::Read, self::Packages, self::Api, self::Full]);
    }
}
