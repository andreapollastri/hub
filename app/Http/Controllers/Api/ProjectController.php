<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\ProjectResource;
use App\Models\Project;
use App\Services\People\PeopleSettings;
use App\Services\ProjectEditor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;

class ProjectController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        return ProjectResource::collection($request->user()->projects()
            ->withCount(['repositories', 'members'])
            ->orderBy('name')->orderBy('projects.id')
            ->simplePaginate($this->perPage($request, self::ALL))->withQueryString());
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless(PeopleSettings::current()->mayCreateProjects($request->user()), 403, 'On this Hub an administrator creates the projects.');
        $project = Project::start($request->user(), $request->validate(Project::rules()));

        return $this->resource($request, $project)->response()->setStatusCode(201);
    }

    public function show(Request $request, Project $project): ProjectResource
    {
        $this->knowsProject($request, $project);

        return $this->resource($request, $project);
    }

    /** What is not named stays as it is. */
    public function update(Request $request, Project $project, ProjectEditor $editor): ProjectResource
    {
        $this->ownsProject($request, $project);
        $now = ['name' => $project->name, 'slug' => $project->slug, 'description' => $project->description, 'stack' => $project->stack->value];
        $data = Validator::make($request->only(array_keys($now)) + $now, ProjectEditor::rules($project), ProjectEditor::messages())->validate();
        $editor->update($project, $data, $request->user());

        return $this->resource($request, $project);
    }

    /** With everything in it, so its address has to be repeated: ?confirmation=. */
    public function destroy(Request $request, Project $project, ProjectEditor $editor): Response
    {
        $this->ownsProject($request, $project);
        $editor->delete($project, (string) $request->input('confirmation'), $request->user());

        return response()->noContent();
    }

    /** The project as the list gives it, with the role of the person in it. */
    private function resource(Request $request, Project $project): ProjectResource
    {
        $mine = $request->user()->projects()->withCount(['repositories', 'members'])->find($project->id);

        return new ProjectResource($mine ?? Project::withCount(['repositories', 'members'])->findOrFail($project->id));
    }
}
