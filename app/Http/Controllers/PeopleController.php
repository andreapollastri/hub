<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Enums\ProjectRole;
use App\Models\Invitation;
use App\Models\Project;
use App\Models\SsoIdentity;
use App\Models\SsoProvider;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\People\Accounts;
use App\Services\People\Invitations;
use App\Services\People\Memberships;
use App\Services\People\PeopleSettings;
use App\Services\People\PersonalData;
use App\Services\Sso\SsoProviders;
use App\Support\Mail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Everybody who has an account on this server and what they reach, for its
 * administrators.
 */
class PeopleController extends Controller
{
    public function __construct(private readonly Accounts $accounts, private readonly AuditLog $audit) {}

    public function index(): Response
    {
        $settings = PeopleSettings::current();

        return Inertia::render('server/people', [
            'people' => User::with(['ssoIdentities', 'projects' => fn ($query) => $query->orderBy('name')])->withExists('passkeys')->orderBy('name')->get()->map(fn (User $user) => self::summary($user) + [
                'projects' => $user->projects->map(fn (Project $project) => ['slug' => $project->slug, 'name' => $project->name, 'role' => $project->pivot->role]),
            ]),
            'projects' => Project::withCount(['repositories', 'members'])->withMax('repositories', 'pushed_at')->orderBy('name')->get()->map(fn (Project $project) => [
                'name' => $project->name,
                'slug' => $project->slug,
                'stack' => $project->stack->label(),
                'repositories_count' => $project->repositories_count,
                'members_count' => $project->members_count,
                'pushed_at' => $project->repositories_max_pushed_at === null ? null : strtotime((string) $project->repositories_max_pushed_at.' UTC'),
            ]),
            'invitations' => Invitation::with(['projects', 'inviter:id,name'])->orderBy('email')->get()->map(fn (Invitation $invitation) => self::invitation($invitation)),
            'settings' => ['registration' => $settings->registration, 'invitations' => $settings->invitations, 'projects' => $settings->projects],
            'roles' => self::roles(),
            'mail' => Mail::works(),
            'providers' => SsoProvider::names(),
        ]);
    }

    public function show(Request $request, User $user, Memberships $memberships): Response
    {
        $user->loadExists('passkeys');

        return Inertia::render('server/person', [
            'person' => self::summary($user) + [
                'created_at' => $user->created_at?->timestamp,
                'address_confirmed' => $user->email_verified_at !== null,
                'identities' => SsoProviders::of($user),
                'tokens' => $user->accessTokens()->orderBy('name')->get()->map(fn ($token) => ['name' => $token->name, 'detail' => $token->access->label(), 'last_used_at' => $token->last_used_at?->timestamp]),
                'ssh_keys' => $user->sshKeys()->orderBy('name')->get()->map(fn ($key) => ['name' => $key->name, 'detail' => 'SSH key '.$key->fingerprint, 'last_used_at' => $key->last_used_at?->timestamp]),
            ],
            'memberships' => $user->projects()->orderBy('name')->get()->map(fn (Project $project) => ['slug' => $project->slug, 'name' => $project->name, 'role' => $project->pivot->role]),
            'projects' => Project::orderBy('name')->get(['name', 'slug']),
            'only_owner_of' => array_map(fn (Project $project) => $project->name, $memberships->onlyOwnerOf($user)),
            'others' => User::whereNull('suspended_at')->whereKeyNot($user->id)->orderBy('name')->get(['id', 'name', 'email'])->map->only('id', 'name', 'email'),
            'roles' => self::roles(),
            'is_me' => $user->is($request->user()),
            'sign_on' => SsoProvider::usable()->isNotEmpty(),
            // With single sign-on only, a password opens nothing to who is not an administrator
            'passwords' => $user->isAdmin() || ! SsoProvider::isTheOnlyWayIn(),
            'mail' => Mail::works(),
        ]);
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $this->accounts->update($user, $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique(User::class)->ignore($user->id)],
        ]), $request->user());

        return back();
    }

    public function admin(Request $request, User $user): RedirectResponse
    {
        $this->accounts->setAdmin($user, $request->validate(['admin' => ['required', 'boolean']])['admin'], $request->user());

        return $request->user()->fresh()->isAdmin() ? back() : to_route('projects.index');
    }

    public function suspended(Request $request, User $user): RedirectResponse
    {
        $request->validate(['suspended' => ['required', 'boolean']])['suspended']
            ? $this->accounts->suspend($user, $request->user())
            : $this->accounts->resume($user, $request->user());

        return back();
    }

    public function passwordLink(Request $request, User $user): RedirectResponse
    {
        return back()->with('secret_link', ['title' => 'A link for '.$user->name.' to choose a new password', 'until' => 'It works once, for an hour.'] + $this->accounts->passwordLink($user, $request->user()));
    }

    public function closeDoors(Request $request, User $user): RedirectResponse
    {
        $this->accounts->closeDoors($user, $request->user());

        return back();
    }

    /** For whoever has a new account at the provider, or an address that somebody else had. */
    public function untie(Request $request, User $user, SsoIdentity $identity, SsoProviders $providers): RedirectResponse
    {
        abort_unless($identity->user_id === $user->id, 404);
        $providers->untie($identity, $request->user());

        return back();
    }

    public function turnOffTwoFactor(Request $request, User $user): RedirectResponse
    {
        $this->accounts->turnOffTwoFactor($user, $request->user());

        return back();
    }

    /** Put a person in a project, change what they do there, or take them out of it. */
    public function membership(Request $request, User $user, Project $project, Memberships $memberships): RedirectResponse
    {
        $role = $request->validate(['role' => ['nullable', Rule::enum(ProjectRole::class)]])['role'] ?? null;

        $role === null
            ? $memberships->remove($project, $user, $request->user())
            : $memberships->set($project, $user, ProjectRole::from($role));

        return back();
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'confirmation' => ['required', 'string', fn ($attribute, $value, $fail) => Str::lower(trim((string) $value)) === $user->email ?: $fail('Write '.$user->email.' to confirm.')],
            'successor' => ['nullable', 'integer', Rule::exists('users', 'id')->whereNull('suspended_at')],
            'erase' => ['boolean'],
        ]);

        abort_if($user->is($request->user()), 403, 'You delete your own account under Settings, Profile.');
        $this->accounts->delete($user, $request->user(), User::find($data['successor'] ?? null), (bool) ($data['erase'] ?? false));

        return to_route('people.index');
    }

    public function export(Request $request, User $user, PersonalData $data): StreamedResponse
    {
        $this->audit->record(AuditAction::DataExported, $request->user(), subject: $user->name, person: $user);

        return self::file($user, $data);
    }

    public static function file(User $user, PersonalData $data): StreamedResponse
    {
        return response()->streamDownload(function () use ($user, $data) {
            echo json_encode($data->of($user), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }, 'hub-'.Str::slug($user->name).'.json', ['Content-Type' => 'application/json']);
    }

    public function settings(Request $request): RedirectResponse
    {
        PeopleSettings::save($request->only('registration', 'invitations', 'projects'), $request->user());

        return back();
    }

    public function invite(Request $request, Invitations $invitations): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'name' => ['nullable', 'string', 'max:255'],
            'projects' => ['array', 'max:100'],
            'projects.*.slug' => ['required', Rule::exists('projects', 'slug')],
            'projects.*.role' => ['required', Rule::enum(ProjectRole::class)],
        ]);
        $ids = Project::whereIn('slug', array_column($data['projects'] ?? [], 'slug'))->pluck('id', 'slug');
        $roles = collect($data['projects'] ?? [])->mapWithKeys(fn (array $row) => [$ids[$row['slug']] => ProjectRole::from($row['role'])])->all();

        return back()->with('secret_link', self::invited($invitations->bring($data['email'], $data['name'] ?? null, $roles, $request->user()), $data['email']));
    }

    public function renewInvitation(Request $request, Invitation $invitation, Invitations $invitations): RedirectResponse
    {
        return back()->with('secret_link', self::invited(['person' => null] + $invitations->renew($invitation, $request->user()), $invitation->email));
    }

    public function withdrawInvitation(Request $request, Invitation $invitation, Invitations $invitations): RedirectResponse
    {
        $invitations->withdraw($invitation, $request->user());

        return back();
    }

    /**
     * What the page says after somebody was invited: the link, once.
     *
     * @param  array{person: User|null, link: string|null, mailed: bool}  $result
     * @return array<string, mixed>
     */
    public static function invited(array $result, string $email): array
    {
        return $result['person'] !== null
            ? ['title' => $result['person']->name.' has an account already and can start at once.', 'until' => null, 'link' => null, 'mailed' => false]
            : ['title' => 'The invitation for '.$email, 'until' => 'It works once, for '.Invitation::DAYS.' days.', 'link' => $result['link'], 'mailed' => $result['mailed']];
    }

    /** @return array<string, mixed> */
    public static function invitation(Invitation $invitation): array
    {
        return [
            'id' => $invitation->id,
            'email' => $invitation->email,
            'name' => $invitation->name,
            'by' => $invitation->inviter?->name,
            'expires_at' => $invitation->expires_at->timestamp,
            'expired' => $invitation->isExpired(),
            'projects' => $invitation->projects->map(fn (Project $project) => ['slug' => $project->slug, 'name' => $project->name, 'role' => $project->pivot->role]),
        ];
    }

    /** @return list<array{value: string, label: string}> */
    public static function roles(): array
    {
        return array_map(fn (ProjectRole $role) => ['value' => $role->value, 'label' => $role->label()], ProjectRole::cases());
    }

    /** @return array<string, mixed> */
    public static function summary(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'admin' => $user->isAdmin(),
            'suspended_at' => $user->suspended_at?->timestamp,
            'last_active_at' => $user->last_active_at?->timestamp,
            'password' => $user->has_password,
            // The slugs of the providers they came in with
            'sign_on' => $user->ssoIdentities->pluck('provider')->unique()->values()->all(),
            'two_factor' => $user->hasTwoFactor(),
            'passkeys' => (bool) $user->passkeys_exists,
        ];
    }
}
