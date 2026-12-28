<?php

namespace App\Http\Controllers;

use App\Enums\ProjectRole;
use App\Models\Invitation;
use App\Models\Project;
use App\Models\User;
use App\Services\People\Invitations;
use App\Services\People\Memberships;
use App\Services\People\PeopleSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The people of a project, for its owners and for the administrators.
 */
class MemberController extends Controller
{
    public function __construct(private readonly Memberships $memberships, private readonly Invitations $invitations) {}

    public function index(Request $request, Project $project): Response
    {
        $role = $this->ownsProject($request, $project);
        $me = $request->user();

        return Inertia::render('projects/members', ProjectController::shared($project, $role) + [
            'members' => $project->members()->orderBy('name')->get()->map(fn (User $member) => [
                'id' => $member->id,
                'name' => $member->name,
                'email' => $member->email,
                'role' => $member->pivot->role,
                'since' => $member->pivot->created_at?->timestamp,
                'last_active_at' => $member->last_active_at?->timestamp,
                'suspended' => $member->isSuspended(),
                'me' => $member->is($me),
            ]),
            'invitations' => $project->invitations()->with('inviter:id,name')->orderBy('email')->get()->map(fn (Invitation $invitation) => [
                'id' => $invitation->id,
                'email' => $invitation->email,
                'role' => $invitation->pivot->role,
                'by' => $invitation->inviter?->name,
                'expires_at' => $invitation->expires_at->timestamp,
                'expired' => $invitation->isExpired(),
            ]),
            // Who can be picked from a list: everybody for an administrator, people one works with for the others
            'known' => User::whereNull('suspended_at')
                ->whereDoesntHave('projects', fn (Builder $query) => $query->whereKey($project->id))
                ->when(! $me->isAdmin(), fn (Builder $query) => $query->whereHas('projects', fn (Builder $theirs) => $theirs->whereIn('projects.id', $me->projects()->select('projects.id'))))
                ->orderBy('name')->limit(500)->get(['name', 'email'])->map->only('name', 'email'),
            'roles' => array_map(fn (ProjectRole $role) => ['value' => $role->value, 'label' => $role->label(), 'description' => $role->description()], ProjectRole::cases()),
            'may_invite' => PeopleSettings::current()->mayInvite($me),
        ]);
    }

    public function store(Request $request, Project $project): RedirectResponse
    {
        $this->ownsProject($request, $project);
        $data = $request->validate(['email' => ['required', 'string', 'lowercase', 'email', 'max:255'], 'role' => ['required', Rule::enum(ProjectRole::class)]]);

        if (User::where('email', $data['email'])->doesntExist() && ! PeopleSettings::current()->mayInvite($request->user())) {
            throw ValidationException::withMessages(['email' => 'Nobody has an account with this address, and here only an administrator invites new people.']);
        }

        $result = $this->invitations->bring($data['email'], null, [$project->id => ProjectRole::from($data['role'])], $request->user());

        return $result['person'] === null ? back()->with('secret_link', PeopleController::invited($result, $data['email'])) : back();
    }

    public function update(Request $request, Project $project, User $user): RedirectResponse
    {
        $this->ownsProject($request, $project);
        abort_if($project->roleOf($user) === null, 404);
        $this->memberships->set($project, $user, ProjectRole::from($request->validate(['role' => ['required', Rule::enum(ProjectRole::class)]])['role']));

        // Whoever gave their own right away has nothing to do on this page any more
        return $project->roleOf($request->user()) === ProjectRole::Owner || $request->user()->isAdmin() ? back() : to_route('projects.show', $project);
    }

    public function destroy(Request $request, Project $project, User $user): RedirectResponse
    {
        $this->ownsProject($request, $project);
        $this->memberships->remove($project, $user, $request->user());

        return $user->is($request->user()) && ! $request->user()->isAdmin() ? to_route('projects.index') : back();
    }

    /** Everybody can go away by themselves, whatever their role. */
    public function leave(Request $request, Project $project): RedirectResponse
    {
        $this->projectRole($request, $project);
        $this->memberships->remove($project, $request->user(), $request->user());

        return to_route('projects.index');
    }

    public function renewInvitation(Request $request, Project $project, int $invitation): RedirectResponse
    {
        $this->ownsProject($request, $project);
        $invitation = $project->invitations()->findOrFail($invitation);

        return back()->with('secret_link', PeopleController::invited(['person' => null] + $this->invitations->renew($invitation, $request->user()), $invitation->email));
    }

    public function withdrawInvitation(Request $request, Project $project, int $invitation): RedirectResponse
    {
        $this->ownsProject($request, $project);
        $this->invitations->withdraw($project->invitations()->findOrFail($invitation), $request->user(), $project);

        return back();
    }
}
