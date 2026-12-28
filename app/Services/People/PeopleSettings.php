<?php

namespace App\Services\People;

use App\Enums\AuditAction;
use App\Models\Setting;
use App\Models\SsoProvider;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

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

    /** With single sign-on only, a new account made with a password would open nothing. */
    public static function strangersCanRegister(): bool
    {
        return self::current()->registration && ! SsoProvider::isTheOnlyWayIn();
    }

    /**
     * @param  array{registration?: bool, invitations?: string, projects?: string}  $values
     */
    public static function change(array $values): void
    {
        Setting::write(self::KEY, $values + Setting::read(self::KEY));
    }

    /**
     * What an administrator decides, all of it at once.
     *
     * @param  array<string, mixed>  $input
     */
    public static function save(array $input, User $by): void
    {
        $data = Validator::make($input, [
            'registration' => ['required', 'boolean'],
            'invitations' => ['required', Rule::in([self::ADMINS, self::OWNERS])],
            'projects' => ['required', Rule::in([self::ADMINS, self::EVERYONE])],
        ])->validate();
        $data['registration'] = (bool) $data['registration'];

        self::change($data);
        app(AuditLog::class)->record(AuditAction::PeopleRulesChanged, $by, subject: 'Registration '.($data['registration'] ? 'open' : 'closed').', invitations by '.$data['invitations'].', projects by '.$data['projects']);
    }

    /** Where registration is open an invitation gives nothing a person could not take. */
    public function mayInvite(User $user): bool
    {
        return $user->isAdmin() || $this->registration || $this->invitations === self::OWNERS;
    }

    public function mayCreateProjects(User $user): bool
    {
        // An access token for one project makes no other. An administrator does it with any other token: it gives them nothing of anybody else's
        return $user->onlyProject === null && ($user->is_admin || $this->projects === self::EVERYONE);
    }
}
