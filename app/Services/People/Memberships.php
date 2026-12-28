<?php

namespace App\Services\People;

use App\Enums\AuditAction;
use App\Enums\ProjectRole;
use App\Events\MembershipChanged;
use App\Models\Project;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Who is in a project and with which role. A project always has an owner:
 * whoever is the last one stays until there is another.
 */
final class Memberships
{
    public function __construct(private readonly AuditLog $audit) {}

    public function set(Project $project, User $user, ProjectRole $role): void
    {
        DB::transaction(function () use ($project, $user, $role) {
            if ($role !== ProjectRole::Owner) {
                $this->keepAnOwner($project, $user, 'role');
            }

            $project->addMember($user, $role);
        });
    }

    public function remove(Project $project, User $user, ?User $by): void
    {
        DB::transaction(function () use ($project, $user, $by) {
            $role = $project->roleOf($user);

            if ($role === null) {
                return;
            }

            $this->keepAnOwner($project, $user, 'member');
            $project->members()->detach($user);
            $this->audit->record(AuditAction::MemberRemoved, $by, $project, $user->is($by) ? 'Left ('.$role->value.')' : $user->name.' ('.$role->value.')', person: $user);
            rescue(fn () => MembershipChanged::dispatch($project, $user, $role, null, $by));
        });
    }

    /**
     * The projects that would be left with nobody to look after them.
     *
     * @return list<Project>
     */
    public function onlyOwnerOf(User $user): array
    {
        return $user->projects()->wherePivot('role', ProjectRole::Owner->value)->orderBy('name')->get()
            ->filter(fn (Project $project) => $this->owners($project, $user) === 0)->values()->all();
    }

    private function keepAnOwner(Project $project, User $user, string $field): void
    {
        if ($project->roleOf($user) === ProjectRole::Owner && $this->owners($project, $user) === 0) {
            throw ValidationException::withMessages([$field => $user->name.' is the only owner of '.$project->name.': make somebody else an owner first.']);
        }
    }

    /** Owners who can do something about it: a suspended account cannot. */
    private function owners(Project $project, User $except): int
    {
        return $project->members()->wherePivot('role', ProjectRole::Owner->value)->where('users.id', '!=', $except->id)->whereNull('users.suspended_at')->count();
    }
}
