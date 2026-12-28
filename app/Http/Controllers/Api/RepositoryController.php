<?php

namespace App\Http\Controllers\Api;

use App\Enums\ProjectRole;
use App\Http\Controllers\Controller;
use App\Models\PipelineRun;
use App\Models\Project;
use App\Models\Repository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The repositories a token reaches, their branches and their pipelines.
 */
class RepositoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $projects = $request->user()->projects()->with(['repositories' => fn ($query) => $query->orderBy('slug')])->orderBy('projects.slug')->get();

        return response()->json(['data' => $projects->flatMap(fn (Project $project) => $project->repositories->map(
            fn (Repository $repository) => $this->repository($repository->setRelation('project', $project), ProjectRole::from($project->pivot->role))
        ))->values()]);
    }

    public function show(Request $request, Project $project, Repository $repository): JsonResponse
    {
        $role = $this->projectRole($request, $project);

        return response()->json(['data' => $this->repository($repository->setRelation('project', $project), $role)]);
    }

    public function branches(Request $request, Project $project, Repository $repository): JsonResponse
    {
        $this->projectRole($request, $project);
        $branches = [];

        foreach ($repository->git()->refs() as $ref => $commit) {
            if (str_starts_with($ref, 'refs/heads/')) {
                $name = substr($ref, strlen('refs/heads/'));
                $branches[] = ['name' => $name, 'commit' => $commit, 'default' => $name === $repository->default_branch];
            }
        }

        return response()->json(['data' => $branches]);
    }

    /**
     * The last 50 runs, the newest first.
     */
    public function pipelines(Request $request, Project $project, Repository $repository): JsonResponse
    {
        $this->projectRole($request, $project);

        $runs = $repository->pipelineRuns()->latest('number')->limit(50)->get();

        return response()->json(['data' => $runs->map(fn (PipelineRun $run) => [
            'number' => $run->number,
            'status' => $run->status->value,
            'trigger' => $run->trigger,
            'ref' => $run->ref,
            'ref_type' => $run->ref_type,
            'commit' => $run->commit_sha,
            'subject' => $run->commit_subject,
            'created_at' => $run->created_at->toIso8601ZuluString(),
            'finished_at' => $run->finished_at?->toIso8601ZuluString(),
            'html_url' => route('pipelines.show', [$project, $repository, $run->number]),
        ])]);
    }

    /**
     * @return array<string, mixed>
     */
    private function repository(Repository $repository, ProjectRole $role): array
    {
        return [
            'full_name' => $repository->fullName(),
            'project' => $repository->project->slug,
            'name' => $repository->slug,
            'description' => $repository->description,
            'default_branch' => $repository->default_branch,
            'pushed_at' => $repository->pushed_at?->toIso8601ZuluString(),
            'clone_url' => $repository->cloneUrl(),
            'html_url' => route('repositories.show', [$repository->project, $repository]),
            'role' => $role->value,
            'can' => ['write' => $role->canWrite(), 'manage' => $role->canManage()],
        ];
    }
}
