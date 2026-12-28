<?php

namespace App\Http\Controllers\Api;

use App\Enums\ProjectRole;
use App\Models\Invitation;
use App\Models\Project;
use App\Models\User;
use App\Services\People\Invitations;
use App\Services\People\Memberships;
use App\Services\People\PeopleSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The people of a project. Its members see each other; its owners decide.
 */
class MemberController extends Controller
{
    public function __construct(private readonly Memberships $memberships, private readonly Invitations $invitations) {}

    public function index(Request $request, Project $project): JsonResponse
    {
        $this->knowsProject($request, $project);

        return $this->data($project->members()->orderBy('name')->get()->map(self::member(...)));
    }

    /** Add somebody by their address, or invite who has no account. */
    public function store(Request $request, Project $project): JsonResponse
    {
        $this->ownsProject($request, $project);
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:255'], 'role' => ['required', Rule::enum(ProjectRole::class)]]);
        $email = strtolower($data['email']);

        if (User::where('email', $email)->doesntExist() && ! PeopleSettings::current()->mayInvite($request->user())) {
            throw ValidationException::withMessages(['email' => 'Nobody has an account with this address, and here only an administrator invites new people.']);
        }

        return $this->brought($this->invitations->bring($email, null, [$project->id => ProjectRole::from($data['role'])], $request->user()), $email);
    }

    public function update(Request $request, Project $project, User $user): JsonResponse
    {
        $this->ownsProject($request, $project);
        abort_if($project->roleOf($user) === null, 404);
        $this->memberships->set($project, $user, ProjectRole::from($request->validate(['role' => ['required', Rule::enum(ProjectRole::class)]])['role']));

        return $this->data(self::member($project->members()->findOrFail($user->id)));
    }

    /** Take somebody out. Everybody can go away by themselves. */
    public function destroy(Request $request, Project $project, User $user): Response
    {
        $user->is($request->user()) ? $this->knowsProject($request, $project) : $this->ownsProject($request, $project);
        abort_if($project->members()->whereKey($user->id)->doesntExist(), 404);
        $this->memberships->remove($project, $user, $request->user());

        return response()->noContent();
    }

    public function invitations(Request $request, Project $project): JsonResponse
    {
        $this->ownsProject($request, $project);

        return $this->data($project->invitations()->with('inviter:id,name')->orderBy('email')->get()->map(fn (Invitation $invitation) => [
            'id' => $invitation->id,
            'email' => $invitation->email,
            'role' => $invitation->pivot->role,
            'invited_by' => $invitation->inviter?->name,
            'expires_at' => $invitation->expires_at->timestamp,
            'expired' => $invitation->isExpired(),
        ]));
    }

    public function renewInvitation(Request $request, Project $project, int $invitation): JsonResponse
    {
        $this->ownsProject($request, $project);
        $invitation = $project->invitations()->findOrFail($invitation);

        return $this->brought(['person' => null] + $this->invitations->renew($invitation, $request->user()), $invitation->email);
    }

    public function withdrawInvitation(Request $request, Project $project, int $invitation): Response
    {
        $this->ownsProject($request, $project);
        $this->invitations->withdraw($project->invitations()->findOrFail($invitation), $request->user(), $project);

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    private static function member(User $member): array
    {
        return $member->only('id', 'name', 'email') + [
            'role' => $member->pivot->role,
            'suspended' => $member->isSuspended(),
            'joined_at' => $member->pivot->created_at?->timestamp,
        ];
    }
}
