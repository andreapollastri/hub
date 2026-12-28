<?php

namespace App\Http\Controllers;

use App\Enums\ProjectRole;
use App\Enums\ProjectStack;
use App\Models\Project;
use App\Models\Repository;
use App\Services\People\PeopleSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ProjectController extends Controller
{
    public function index(Request $request): Response
    {
        $projects = $request->user()->projects()
            ->withCount(['repositories', 'members'])
            ->orderBy('name')
            ->get()
            ->map(fn (Project $project) => [
                'name' => $project->name,
                'slug' => $project->slug,
                'description' => $project->description,
                'stack' => $project->stack->label(),
                'role' => ProjectRole::from($project->pivot->role)->label(),
                'repositories_count' => $project->repositories_count,
                'members_count' => $project->members_count,
                'updated_at' => $project->updated_at->timestamp,
            ]);

        return Inertia::render('projects/index', [
            'projects' => $projects,
            'stacks' => ProjectStack::options(),
            'may_create' => PeopleSettings::current()->mayCreateProjects($request->user()),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(PeopleSettings::current()->mayCreateProjects($request->user()), 403, 'On this Hub an administrator creates the projects.');
        $project = Project::start($request->user(), $request->validate(Project::rules()));

        return to_route('projects.show', $project);
    }

    public function show(Request $request, Project $project): Response
    {
        $role = $this->projectRole($request, $project);

        return Inertia::render('projects/show', self::shared($project, $role) + [
            'repositories' => $project->repositories()->orderBy('name')->get()->map(fn (Repository $repository) => [
                'name' => $repository->name,
                'slug' => $repository->slug,
                'description' => $repository->description,
                'default_branch' => $repository->default_branch,
                'pushed_at' => $repository->pushed_at?->timestamp,
            ]),
            'members' => $project->members()->orderBy('name')->get()->map(fn ($member) => [
                'name' => $member->name,
                'email' => $member->email,
                'role' => ProjectRole::from($member->pivot->role)->label(),
                'me' => $member->is($request->user()),
            ]),
        ]);
    }

    /**
     * Props every page of a project needs. An administrator who is not a
     * member has no role, and still looks after it.
     *
     * @return array<string, mixed>
     */
    public static function shared(Project $project, ?ProjectRole $role): array
    {
        return [
            'project' => [
                'name' => $project->name,
                'slug' => $project->slug,
                'description' => $project->description,
                'stack' => $project->stack->label(),
            ],
            'can' => self::abilities($role),
        ];
    }

    /** @return array{read: bool, write: bool, manage: bool, own: bool} */
    public static function abilities(?ProjectRole $role): array
    {
        return [
            'read' => $role !== null,
            'write' => (bool) $role?->canWrite(),
            'manage' => (bool) $role?->canManage(),
            'own' => $role === ProjectRole::Owner || request()->user()?->isAdmin() === true,
        ];
    }
}
