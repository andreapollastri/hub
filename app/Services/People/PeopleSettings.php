<?php

namespace App\Services\People;

use App\Models\Setting;
use App\Models\User;

/**
 * Who can come in and who can bring others: decided by an administrator
 * under People. Until somebody decides, registration is what .env says.
 */
final readonly class PeopleSettings
{
    public const KEY = 'people';

    public const ADMINS = 'admins';

    public const OWNERS = 'owners';

    public const EVERYONE = 'everyone';

    public function __construct(
        /** Whoever reaches the sign-in page can create an account. */
        public bool $registration,
        /** Who can bring in somebody who has no account: "admins" or "owners" (of a project). */
        public string $invitations = self::ADMINS,
        /** Who can create a project: "everyone" or "admins". */
        public string $projects = self::EVERYONE,
    ) {}

    public static function current(): self
    {
        $stored = Setting::read(self::KEY);

        return new self(
            (bool) ($stored['registration'] ?? config('hub.registration')),
            ($stored['invitations'] ?? null) === self::OWNERS ? self::OWNERS : self::ADMINS,
            ($stored['projects'] ?? null) === self::ADMINS ? self::ADMINS : self::EVERYONE,
        );
    }

    /**
     * @param  array{registration?: bool, invitations?: string, projects?: string}  $values
     */
    public static function change(array $values): void
    {
        Setting::write(self::KEY, $values + Setting::read(self::KEY));
    }

    /** Where registration is open an invitation gives nothing a person could not take. */
    public function mayInvite(User $user): bool
    {
        return $user->isAdmin() || $this->registration || $this->invitations === self::OWNERS;
    }

    public function mayCreateProjects(User $user): bool
    {
        // An access token for one project makes no other
        return $user->onlyProject === null && ($user->isAdmin() || $this->projects === self::EVERYONE);
    }
}
