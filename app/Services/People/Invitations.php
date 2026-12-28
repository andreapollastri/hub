<?php

namespace App\Services\People;

use App\Enums\AuditAction;
use App\Enums\ProjectRole;
use App\Models\Invitation;
use App\Models\Project;
use App\Models\User;
use App\Notifications\Invited;
use App\Services\Audit\AuditLog;
use App\Support\Mail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Brings in people who have no account: they get a link, choose a password
 * and find the projects they were invited to.
 */
final class Invitations
{
    public function __construct(private readonly AuditLog $audit, private readonly Memberships $memberships) {}

    /**
     * Whoever has an account is added to the projects at once. The others get
     * an invitation, or one more project in the one they have.
     *
     * @param  array<int, ProjectRole>  $roles  the projects, by id
     * @return array{person: User|null, link: string|null, mailed: bool}
     */
    public function bring(string $email, ?string $name, array $roles, User $by): array
    {
        $email = Str::lower(trim($email));

        if ($person = User::firstWhere('email', $email)) {
            foreach (Project::findMany(array_keys($roles)) as $project) {
                $this->memberships->set($project, $person, $roles[$project->id]);
            }

            return ['person' => $person, 'link' => null, 'mailed' => false];
        }

        $plain = Str::random(48);

        $invitation = DB::transaction(function () use ($email, $name, $roles, $by, $plain) {
            $invitation = Invitation::firstOrNew(['email' => $email]);
            $invitation->fill(['name' => $name ?: $invitation->name]);
            $invitation->forceFill(['token_hash' => hash('sha256', $plain), 'invited_by' => $by->id, 'expires_at' => now()->addDays(Invitation::DAYS)])->save();
            $invitation->projects()->syncWithoutDetaching(array_map(fn (ProjectRole $role) => ['role' => $role->value], $roles));

            return $invitation;
        });

        $this->audit->record(AuditAction::Invited, $by, count($roles) === 1 ? Project::find(array_key_first($roles)) : null, $email);

        return ['person' => null, ...$this->send($invitation, $plain, $by)];
    }

    /**
     * A new link, for one that was lost or has expired. The old one stops working.
     *
     * @return array{link: string, mailed: bool}
     */
    public function renew(Invitation $invitation, User $by): array
    {
        $plain = Str::random(48);
        $invitation->forceFill(['token_hash' => hash('sha256', $plain), 'expires_at' => now()->addDays(Invitation::DAYS)])->save();

        return $this->send($invitation, $plain, $by);
    }

    /** Take the project out of the invitation, and the invitation away when nothing is left of it. */
    public function withdraw(Invitation $invitation, User $by, ?Project $project = null): void
    {
        if ($project !== null) {
            $invitation->projects()->detach($project);
        }

        if ($project === null || $invitation->projects()->doesntExist()) {
            $invitation->delete();
        }

        $this->audit->record(AuditAction::InvitationWithdrawn, $by, $project, $invitation->email);
    }

    /** Give the person what the invitation promised. */
    public function accept(Invitation $invitation, User $user): void
    {
        DB::transaction(function () use ($invitation, $user) {
            foreach ($invitation->projects as $project) {
                // Somebody who is in already keeps the role they have
                if ($project->roleOf($user) === null) {
                    $project->addMember($user, ProjectRole::from($project->pivot->role));
                }
            }

            $invitation->delete();
        });
    }

    /**
     * @return array{link: string, mailed: bool}
     */
    private function send(Invitation $invitation, string $plain, User $by): array
    {
        $link = route('invitations.show', $plain);
        $mailed = Mail::works() && rescue(function () use ($invitation, $link, $by) {
            Notification::route('mail', $invitation->email)->notify(new Invited($link, $by->name, $invitation->projects()->pluck('name')->all()));

            return true;
        }, false);

        return ['link' => $link, 'mailed' => $mailed];
    }
}
