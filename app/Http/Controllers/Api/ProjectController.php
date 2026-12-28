<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\ProjectResource;
use App\Models\Project;
use App\Services\People\PeopleSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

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
        $this->projectRole($request, $project);

        return $this->resource($request, $project);
    }

    /** The project as the list gives it, with the role of the person in it. */
    private function resource(Request $request, Project $project): ProjectResource
    {
        return new ProjectResource($request->user()->projects()->withCount(['repositories', 'members'])->findOrFail($project->id));
    }
}
