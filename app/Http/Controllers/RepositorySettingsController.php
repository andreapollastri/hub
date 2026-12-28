<?php

namespace App\Http\Controllers;

use App\Enums\ProjectRole;
use App\Models\Project;
use App\Models\Repository;
use App\Models\User;
use App\Services\Git\BranchRules;
use App\Services\RepositoryEditor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The settings of a repository. Maintainers describe it and choose its
 * default branch; its name, its project and its end are for the owners.
 */
class RepositorySettingsController extends Controller
{
    public function __construct(private readonly RepositoryEditor $editor) {}

    public function edit(Request $request, Project $project, Repository $repository): Response
    {
        $role = $this->allowed($request, $project);

        return Inertia::render('repositories/settings', RepositoryController::shared($project, $repository, $role) + [
            'branches' => $repository->git()->branches(),
            'targets' => $this->targets($request->user(), $project)->map(fn (Project $target) => ['value' => $target->slug, 'label' => $target->name])->values(),
            'rules' => $repository->branchRules->map(BranchRules::present(...)),
            'counts' => [
                'pipelines' => $repository->pipelineRuns()->count(),
                'packages' => $repository->packages()->count(),
                'webhooks' => $repository->webhooks()->count(),
                'deploy_tokens' => $repository->deployTokens()->count(),
            ],
        ]);
    }

    public function update(Request $request, Project $project, Repository $repository): RedirectResponse
    {
        $this->allowed($request, $project);

        if ($request->has('name') && $request->input('name') !== $repository->slug) {
            $this->ownsProject($request, $project);
        }

        $this->editor->update($repository, $request->only('name', 'description', 'default_branch'), $request->user());

        return to_route('repositories.settings', [$project, $repository]);
    }

    public function move(Request $request, Project $project, Repository $repository): RedirectResponse
    {
        $this->ownsProject($request, $project);
        $target = $this->targets($request->user(), $project)->firstWhere('slug', $request->input('project'))
            ?? throw ValidationException::withMessages(['project' => 'Choose a project you are an owner or a maintainer of.']);
        $this->editor->move($repository, $target, $request->user());

        return to_route('repositories.settings', [$target, $repository]);
    }

    public function destroy(Request $request, Project $project, Repository $repository): RedirectResponse
    {
        $role = $this->ownsProject($request, $project);
        $this->editor->delete($repository, (string) $request->input('confirmation'), $request->user());

        return to_route($role === null ? 'projects.settings' : 'projects.show', $project);
    }

    /** A rule for the branches with a certain name, new or changed. */
    public function protect(Request $request, Project $project, Repository $repository, BranchRules $rules, ?int $rule = null): RedirectResponse
    {
        $this->ownsProject($request, $project);
        $rules->save($repository, $rule === null ? null : $repository->branchRules()->findOrFail($rule), $request->only('pattern', 'push', 'merge', 'force', 'delete', 'approvals', 'pipeline', 'security'), $request->user());

        return back();
    }

    public function unprotect(Request $request, Project $project, Repository $repository, BranchRules $rules, int $rule): RedirectResponse
    {
        $this->ownsProject($request, $project);
        $rules->remove($repository, $repository->branchRules()->findOrFail($rule), $request->user());

        return back();
    }

    private function allowed(Request $request, Project $project): ?ProjectRole
    {
        return $request->user()->isAdmin() ? $project->roleOf($request->user()) : $this->projectRole($request, $project, 'manage');
    }

    /**
     * Where a person can bring a repository: where they could create one.
     *
     * @return Collection<int, Project>
     */
    public static function targets(User $user, Project $from): Collection
    {
        $projects = $user->isAdmin() ? Project::query() : $user->projects()->wherePivotIn('role', [ProjectRole::Owner->value, ProjectRole::Maintainer->value]);

        return $projects->where('projects.id', '!=', $from->id)->orderBy('name')->get();
    }
}
