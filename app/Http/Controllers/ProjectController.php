<?php

namespace App\Http\Controllers;

use App\Enums\ProjectRole;
use App\Enums\ProjectStack;
use App\Models\Project;
use App\Models\Repository;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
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
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:200'],
            'stack' => ['required', Rule::enum(ProjectStack::class)],
        ]);

        $project = Project::create($data + ['slug' => Project::uniqueSlug($data['name'])]);
        $project->addMember($request->user(), ProjectRole::Owner);

        return to_route('projects.show', $project);
    }

    public function show(Request $request, Project $project): Response
    {
        $role = $this->projectRole($request, $project);

        return Inertia::render('projects/show', [
            'project' => [
                'name' => $project->name,
                'slug' => $project->slug,
                'description' => $project->description,
                'stack' => $project->stack->label(),
            ],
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
            ]),
            'can' => ['manage' => $role->canManage(), 'write' => $role->canWrite()],
        ]);
    }
}
