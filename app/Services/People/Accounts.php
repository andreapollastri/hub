<?php

namespace App\Services\People;

use App\Enums\AuditAction;
use App\Enums\ProjectRole;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Security\Sessions;
use App\Services\Security\TwoFactor;
use App\Support\Mail;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

/**
 * What an administrator does with somebody's account. Every line of it goes
 * in the security log, where the person finds it too.
 */
final class Accounts
{
    public function __construct(
        private readonly AuditLog $audit,
        private readonly Sessions $sessions,
        private readonly TwoFactor $twoFactor,
        private readonly Memberships $memberships,
        private readonly PersonalData $data,
    ) {}

    /**
     * @param  array{name: string, email: string}  $data
     */
    public function update(User $user, array $data, User $by): void
    {
        $user->fill($data);

        if ($user->isDirty('email')) {
            $this->audit->record(AuditAction::EmailChanged, $by, subject: $user->getOriginal('email').' → '.$user->email, person: $user);
        }

        // An administrator who saves an address says that it is theirs
        $user->forceFill(['email_verified_at' => $user->isDirty('email') ? now() : $user->email_verified_at ?? now()])->save();
    }

    /** @param string|null $through the provider that decided, when no administrator did */
    public function setAdmin(User $user, bool $admin, ?User $by, ?string $through = null): void
    {
        if (! $admin) {
            $this->keepAnAdmin($user);
        }

        $user->forceFill(['is_admin' => $admin])->save();

        if ($user->wasChanged('is_admin')) {
            $this->audit->record($admin ? AuditAction::AdminGranted : AuditAction::AdminRevoked, $by ?? $user, subject: $by === null || $by->is($user) ? $through : $user->name, person: $user);
        }
    }

    /** The account stays with everything it has, and opens nothing until it comes back. */
    public function suspend(User $user, User $by): void
    {
        if ($user->is($by)) {
            throw ValidationException::withMessages(['account' => 'You cannot suspend your own account.']);
        }

        $this->keepAnAdmin($user);
        $user->forceFill(['suspended_at' => now()])->save();
        $this->sessions->endOthers($user);
        $this->audit->record(AuditAction::AccountSuspended, $by, subject: $user->name, person: $user);
    }

    public function resume(User $user, User $by): void
    {
        $user->forceFill(['suspended_at' => null])->save();
        $this->audit->record(AuditAction::AccountResumed, $by, subject: $user->name, person: $user);
    }

    /**
     * A link to choose a new password: sent when Hub sends email, and always
     * given back, because a person who cannot sign in is often on the phone.
     *
     * @return array{link: string, mailed: bool}
     */
    public function passwordLink(User $user, User $by): array
    {
        $token = Password::broker()->createToken($user);
        $mailed = Mail::works() && rescue(function () use ($user, $token) {
            $user->notify(new ResetPassword($token));

            return true;
        }, false);
        $this->audit->record(AuditAction::PasswordLinkMade, $by, subject: $user->name, person: $user);

        return ['link' => route('password.reset', ['token' => $token, 'email' => $user->email]), 'mailed' => $mailed];
    }

    /** Everything that opens Hub in their name, but the password: for a laptop that was lost. */
    public function closeDoors(User $user, User $by): void
    {
        DB::transaction(function () use ($user) {
            $user->accessTokens()->delete();
            $user->sshKeys()->delete();
        });
        $this->sessions->endOthers($user);
        $this->audit->record(AuditAction::DoorsClosed, $by, subject: $user->name, person: $user);
    }

    public function turnOffTwoFactor(User $user, User $by): void
    {
        $this->twoFactor->disable($user, $by);
        $user->passkeys()->delete();
    }

    /**
     * Delete an account. The projects that would be left without an owner go
     * to the successor; without one, the account stays.
     */
    public function delete(User $user, User $by, ?User $successor = null, bool $erase = false): void
    {
        $this->keepAnAdmin($user);

        DB::transaction(function () use ($user, $by, $successor, $erase) {
            foreach ($this->memberships->onlyOwnerOf($user) as $project) {
                if ($successor === null || $successor->is($user)) {
                    throw ValidationException::withMessages(['account' => $user->name.' is the only owner of '.$project->name.'. Give the project another owner, or delete it, first.']);
                }

                $this->memberships->set($project, $successor, ProjectRole::Owner);
            }

            if ($erase) {
                $this->data->erase($user);
            }

            $this->audit->record(AuditAction::AccountDeleted, $user->is($by) ? $user : $by, subject: $erase ? 'Account '.$user->id.', with its name in the log' : $user->email);
            $this->sessions->endOthers($user);
            $user->delete();
        });
    }

    public function isOnlyAdmin(User $user): bool
    {
        return $user->isAdmin() && User::where('is_admin', true)->whereNull('suspended_at')->whereKeyNot($user->id)->doesntExist();
    }

    private function keepAnAdmin(User $user): void
    {
        if ($this->isOnlyAdmin($user)) {
            throw ValidationException::withMessages(['account' => $user->name.' is the only administrator: make another account one first.']);
        }
    }
}
