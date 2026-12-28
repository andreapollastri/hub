<?php

namespace App\Services\Sso;

use App\Enums\AuditAction;
use App\Enums\SsoRole;
use App\Http\Middleware\KnowThePerson;
use App\Models\Invitation;
use App\Models\SsoIdentity;
use App\Models\SsoProvider;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\People\Accounts;
use App\Services\People\Invitations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Decides whose account a verified sign-in opens.
 *
 * The id the provider gives a person is the key. The address is used once, to
 * find the account the first time, and only when the provider vouches for it.
 */
final class SsoProvisioner
{
    public function __construct(
        private readonly AuditLog $audit,
        private readonly Accounts $accounts,
        private readonly Invitations $invitations,
    ) {}

    /**
     * @param  array<string, mixed>  $claims  of a verified ID token, completed with UserInfo
     * @param  Invitation|null  $invitation  the link they came from
     * @param  User|null  $here  who is signed in already, and came back only to prove it is them
     */
    public function resolve(SsoProvider $provider, array $claims, ?Invitation $invitation = null, ?User $here = null): User
    {
        $email = $this->email($provider, $claims);

        if (($provider->allowed_domains ?? []) !== [] && $email === null) {
            throw $this->noVerifiedEmail($provider);
        }

        if ($email !== null && ! $provider->allowsEmail($email)) {
            throw SsoException::because('address not allowed', 'People with this email address cannot sign in here.');
        }

        return DB::transaction(function () use ($provider, $claims, $email, $invitation, $here) {
            $subject = (string) $claims['sub'];
            $user = SsoIdentity::with('user')->where('provider', $provider->slug)->where('subject', $subject)->first()?->user;

            // Before an account is made or tied: whoever is signed in goes on as themselves or not at all
            if ($here !== null && ! ($user?->is($here) ?? $email === $here->email)) {
                throw SsoException::because('another account', $provider->name.' says you are somebody else than '.$here->email.', who is signed in here. Sign out first.');
            }

            $invitation ??= $email === null ? null : Invitation::where('email', $email)->where('expires_at', '>', now())->first();
            $user ??= $this->find($provider, $email, $here) ?? $this->create($provider, $claims, $email, $invitation);

            if ($user->isSuspended()) {
                throw SsoException::because('suspended account', KnowThePerson::MESSAGE);
            }

            SsoIdentity::updateOrCreate(
                ['provider' => $provider->slug, 'subject' => $subject],
                ['user_id' => $user->id, 'email' => $email, 'last_login_at' => now()],
            );

            if ($provider->sync_roles && ! $user->wasRecentlyCreated) {
                $this->follow($provider, $claims, $user);
            }

            if ($invitation !== null) {
                $this->invitations->accept($invitation, $user);
            }

            return $user;
        });
    }

    /** The account with the address the provider vouches for. */
    private function find(SsoProvider $provider, ?string $email, ?User $here): ?User
    {
        $user = User::firstWhere('email', $email ?? throw $this->noVerifiedEmail($provider));

        if ($user === null) {
            return null;
        }

        // An address can pass to somebody else. Whoever has it now must not find the account of who had it before.
        if ($user->ssoIdentities()->where('provider', $provider->slug)->exists()) {
            throw SsoException::because('address of another person', 'The account with this address belongs to another person of '.$provider->name.'. An administrator of this Hub can untie it, on their page under People.');
        }

        // They wrote the address themselves. Whoever wrote the one of somebody else would share an account with them.
        if ($user->email_verified_at === null && $here === null) {
            throw SsoException::because('address nobody confirmed', 'There is an account with your address already, and nobody confirmed that it is yours. Sign in to it with its password and connect '.$provider->name.' under Settings › Security, or ask an administrator of this Hub.');
        }

        $user->forceFill(['email_verified_at' => $user->email_verified_at ?? now()])->save();
        $this->audit->record(AuditAction::SsoLinked, $user, subject: $provider->name);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function create(SsoProvider $provider, array $claims, ?string $email, ?Invitation $invitation): User
    {
        // An invitation is an administrator who said yes already
        if (! $provider->create_users && $invitation === null) {
            throw SsoException::because('no account', 'There is no account for '.$email.' on this Hub. Ask an administrator to invite you.');
        }

        $role = $this->role($provider, $claims) ?? SsoRole::tryFrom((string) $provider->default_role) ?? SsoRole::Member;

        $user = new User(['name' => $this->name($claims, (string) $email), 'email' => $email]);
        // Nobody knows this password. They come in through the provider, or choose one later.
        $user->forceFill(['password' => Str::password(40), 'has_password' => false, 'email_verified_at' => now()])->save();
        $this->audit->record(AuditAction::Registered, $user, subject: 'With '.$provider->name);

        if ($role === SsoRole::Admin) {
            $this->accounts->setAdmin($user, true, null, $provider->name);
        }

        return $user;
    }

    /**
     * The address the provider vouches for, or null.
     *
     * @param  array<string, mixed>  $claims
     */
    private function email(SsoProvider $provider, array $claims): ?string
    {
        $email = $claims[$provider->email_claim ?: 'email'] ?? null;

        if (! is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 255) {
            return null;
        }

        return $provider->trust_email || filter_var($claims['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN) ? Str::lower($email) : null;
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function name(array $claims, string $email): string
    {
        foreach (['name', 'preferred_username', 'nickname'] as $claim) {
            if (is_string($claims[$claim] ?? null) && trim($claims[$claim]) !== '') {
                return Str::limit(trim($claims[$claim]), 250, '');
            }
        }

        return Str::headline(Str::before($email, '@'));
    }

    /**
     * What the first rule that finds its value in the claim says.
     *
     * @param  array<string, mixed>  $claims
     */
    private function role(SsoProvider $provider, array $claims): ?SsoRole
    {
        if (blank($provider->role_claim)) {
            return null;
        }

        $claim = array_key_exists($provider->role_claim, $claims) ? $claims[$provider->role_claim] : data_get($claims, $provider->role_claim, []);
        $values = array_map(strval(...), array_filter((array) $claim, is_scalar(...)));

        foreach ($provider->role_map ?? [] as $rule) {
            if (in_array($rule['value'], $values, true)) {
                return SsoRole::tryFrom($rule['role']);
            }
        }

        return null;
    }

    /**
     * Keep the right of administrator as the provider has it. The last one
     * keeps it whatever the provider says.
     *
     * @param  array<string, mixed>  $claims
     */
    private function follow(SsoProvider $provider, array $claims, User $user): void
    {
        $role = $this->role($provider, $claims);

        if ($role === null || ($role === SsoRole::Admin) === (bool) $user->is_admin || ($role === SsoRole::Member && $this->accounts->isOnlyAdmin($user))) {
            return;
        }

        $this->accounts->setAdmin($user, $role === SsoRole::Admin, null, $provider->name);
    }

    private function noVerifiedEmail(SsoProvider $provider): SsoException
    {
        return SsoException::because('no verified address', $provider->name.' did not confirm your email address, so Hub cannot tell which account is yours.');
    }
}
