<?php

namespace App\Http\Controllers\Api;

use App\Enums\AuditAction;
use App\Enums\ProjectRole;
use App\Http\Controllers\PeopleController as Pages;
use App\Models\Invitation;
use App\Models\Project;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\People\Accounts;
use App\Services\People\Invitations;
use App\Services\People\Memberships;
use App\Services\People\PeopleSettings;
use App\Services\People\PersonalData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * The accounts of this server, for administrators. What opens the account of
 * somebody else, a link for a new password or a second factor turned off, is
 * for the browser only.
 */
class PeopleController extends Controller
{
    public function __construct(private readonly Accounts $accounts) {}

    /** Everybody, or who has this ?email=. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $email = $request->validate(['email' => ['nullable', 'string', 'max:255']])['email'] ?? null;

        return $this->page(User::with(['ssoIdentities', 'projects' => fn ($projects) => $projects->orderBy('name')])->withExists('passkeys')->when($email, fn ($people, string $email) => $people->where('email', strtolower($email)))
            ->orderBy('name')->orderBy('id')->simplePaginate($this->perPage($request, self::ALL)), self::person(...));
    }

    public function show(User $user): JsonResponse
    {
        return $this->data(self::person($user->loadExists('passkeys')));
    }

    /** Each field is a decision of its own: name and email, admin, suspended. */
    public function update(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'name' => ['string', 'min:1', 'max:255'],
            'email' => ['string', 'email', 'max:255', Rule::unique(User::class)->ignore($user->id)],
            'admin' => ['boolean'],
            'suspended' => ['boolean'],
        ]);

        if (isset($data['name']) || isset($data['email'])) {
            $this->accounts->update($user, ['name' => $data['name'] ?? $user->name, 'email' => strtolower($data['email'] ?? $user->email)], $request->user());
        }

        if (isset($data['admin']) && (bool) $data['admin'] !== $user->is_admin) {
            $this->accounts->setAdmin($user, (bool) $data['admin'], $request->user());
        }

        if (isset($data['suspended']) && (bool) $data['suspended'] !== $user->isSuspended()) {
            $data['suspended'] ? $this->accounts->suspend($user, $request->user()) : $this->accounts->resume($user, $request->user());
        }

        return $this->show($user->refresh());
    }

    /** Their browsers signed out, their tokens and keys deleted. */
    public function closeDoors(Request $request, User $user): Response
    {
        $this->accounts->closeDoors($user, $request->user());

        return response()->noContent();
    }

    public function destroy(Request $request, User $user): Response
    {
        $data = $request->validate([
            'confirmation' => ['required', 'string', fn ($attribute, $value, $fail) => Str::lower(trim((string) $value)) === $user->email ?: $fail('Write '.$user->email.' to confirm.')],
            'successor' => ['nullable', 'integer', Rule::exists('users', 'id')->whereNull('suspended_at')],
            'erase' => ['boolean'],
        ]);

        abort_if($user->is($request->user()), 403, 'You delete your own account with the browser.');
        $this->accounts->delete($user, $request->user(), User::find($data['successor'] ?? null), (bool) ($data['erase'] ?? false));

        return response()->noContent();
    }

    /** Everything Hub holds about a person. */
    public function export(Request $request, User $user, PersonalData $data, AuditLog $audit): JsonResponse
    {
        $audit->record(AuditAction::DataExported, $request->user(), subject: $user->name, person: $user);

        return response()->json(['data' => $data->of($user)]);
    }

    /** Put a person in a project, or change what they do there. */
    public function join(Request $request, User $user, Project $project, Memberships $memberships): JsonResponse
    {
        $memberships->set($project, $user, ProjectRole::from($request->validate(['role' => ['required', Rule::enum(ProjectRole::class)]])['role']));

        return $this->show($user);
    }

    public function leave(Request $request, User $user, Project $project, Memberships $memberships): Response
    {
        abort_if($project->members()->whereKey($user->id)->doesntExist(), 404);
        $memberships->remove($project, $user, $request->user());

        return response()->noContent();
    }

    public function invitations(): JsonResponse
    {
        return $this->data(Invitation::with(['projects', 'inviter:id,name'])->orderBy('email')->get()->map(Pages::invitation(...)));
    }

    /** Somebody new, with the projects to find: {"projects": {"shop": "developer"}}. */
    public function invite(Request $request, Invitations $invitations): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'name' => ['nullable', 'string', 'max:255'],
            'projects' => ['array', 'max:100', function (string $attribute, mixed $value, \Closure $fail) {
                if (is_array($value) && ($unknown = array_diff(array_map(strval(...), array_keys($value)), Project::whereIn('slug', array_keys($value))->pluck('slug')->all())) !== []) {
                    $fail('There is no project '.implode(', ', $unknown).'.');
                }
            }],
            'projects.*' => [Rule::enum(ProjectRole::class)],
        ]);
        $roles = Project::whereIn('slug', array_keys($data['projects'] ?? []))->get()->mapWithKeys(fn (Project $project) => [$project->id => ProjectRole::from($data['projects'][$project->slug])])->all();

        return $this->brought($invitations->bring($data['email'], $data['name'] ?? null, $roles, $request->user()), strtolower($data['email']));
    }

    public function renewInvitation(Request $request, Invitation $invitation, Invitations $invitations): JsonResponse
    {
        return $this->brought(['person' => null] + $invitations->renew($invitation, $request->user()), $invitation->email);
    }

    public function withdrawInvitation(Request $request, Invitation $invitation, Invitations $invitations): Response
    {
        $invitations->withdraw($invitation, $request->user());

        return response()->noContent();
    }

    public function settings(): JsonResponse
    {
        $settings = PeopleSettings::current();

        return $this->data(['registration' => $settings->registration, 'invitations' => $settings->invitations, 'projects' => $settings->projects]);
    }

    /** The ones that are named; the others stay as they are. */
    public function saveSettings(Request $request): JsonResponse
    {
        PeopleSettings::save($request->only('registration', 'invitations', 'projects') + (array) PeopleSettings::current(), $request->user());

        return $this->settings();
    }

    /** @return array<string, mixed> */
    private static function person(User $user): array
    {
        return Pages::summary($user) + ['projects' => $user->projects->map(fn (Project $project) => ['slug' => $project->slug, 'name' => $project->name, 'role' => $project->pivot->role])];
    }
}
