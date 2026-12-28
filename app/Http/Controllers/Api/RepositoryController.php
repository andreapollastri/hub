<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\CommitResource;
use App\Http\Resources\RefResource;
use App\Http\Resources\RepositoryResource;
use App\Models\Project;
use App\Models\Repository;
use App\Services\RepositoryCreator;
use App\Services\RepositoryEditor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Pagination\Paginator;
use Illuminate\Validation\ValidationException;

class RepositoryController extends Controller
{
    /** Every repository the person reaches, project by project. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $projects = $request->user()->projects()->get()->keyBy('id');

        $page = Repository::query()
            ->whereIn('project_id', $projects->keys())
            ->orderBy(Project::select('slug')->whereColumn('projects.id', 'repositories.project_id'))->orderBy('slug')
            ->simplePaginate($this->perPage($request, self::ALL))->withQueryString();

        // The project that came through the person knows their role in it.
        $page->each(fn (Repository $repository) => $repository->setRelation('project', $projects[$repository->project_id]));

        return RepositoryResource::collection($page);
    }

    public function ofProject(Request $request, Project $project): AnonymousResourceCollection
    {
        $this->knowsProject($request, $project);
        $mine = $this->mine($request, $project);

        $page = $project->repositories()->orderBy('slug')->simplePaginate($this->perPage($request, self::ALL))->withQueryString();
        $page->each(fn (Repository $repository) => $repository->setRelation('project', $mine));

        return RepositoryResource::collection($page);
    }

    public function store(Request $request, Project $project, RepositoryCreator $creator): JsonResponse
    {
        $this->projectRole($request, $project, 'manage');

        $repository = $creator->create($project, $request->user(), $request->only('name', 'description', 'readme'));

        return RepositoryResource::make($repository->setRelation('project', $this->mine($request, $project)))->response()->setStatusCode(201);
    }

    public function show(Request $request, Project $project, Repository $repository): RepositoryResource
    {
        $this->knowsProject($request, $project);

        return $this->resource($request, $project, $repository);
    }

    /** What is not named stays as it is. The name, and with it the address, is for the owners. */
    public function update(Request $request, Project $project, Repository $repository, RepositoryEditor $editor): RepositoryResource
    {
        $renames = $request->has('name') && $request->input('name') !== $repository->slug;
        $renames || $request->user()->isAdmin() ? $this->ownsProject($request, $project) : $this->projectRole($request, $project, 'manage');
        $editor->update($repository, $request->only('name', 'description', 'default_branch'), $request->user());

        return $this->resource($request, $project, $repository->refresh());
    }

    /** To another project: {"project": "library"}. */
    public function move(Request $request, Project $project, Repository $repository, RepositoryEditor $editor): RepositoryResource
    {
        $this->ownsProject($request, $project);
        $target = $editor->targets($request->user(), $project)->firstWhere('slug', $request->input('project'))
            ?? throw ValidationException::withMessages(['project' => 'Choose a project you are an owner or a maintainer of.']);
        $editor->move($repository, $target, $request->user());

        return $this->resource($request, $target, $repository->refresh());
    }

    /** With its history, so its address has to be repeated: ?confirmation=shop/api. */
    public function destroy(Request $request, Project $project, Repository $repository, RepositoryEditor $editor): Response
    {
        $this->ownsProject($request, $project);
        $editor->delete($repository, (string) $request->input('confirmation'), $request->user());

        return response()->noContent();
    }

    public function branches(Request $request, Project $project, Repository $repository): AnonymousResourceCollection
    {
        return $this->refs($request, $project, $repository, 'heads');
    }

    public function tags(Request $request, Project $project, Repository $repository): AnonymousResourceCollection
    {
        return $this->refs($request, $project, $repository, 'tags');
    }

    /** The history of a branch, a tag or a commit: ?ref=, the default branch without it. */
    public function commits(Request $request, Project $project, Repository $repository): AnonymousResourceCollection
    {
        $this->projectRole($request, $project);

        $data = $request->validate(['ref' => ['nullable', 'string', 'max:255'], 'page' => ['integer', 'min:1', 'max:1000000']]);
        $git = $repository->git();
        $ref = $data['ref'] ?? $repository->default_branch;
        $commit = $git->resolveCommit($ref);

        // An empty repository has no history; a name nobody knows is a mistake.
        abort_if($commit === null && isset($data['ref']), 404, 'There is no branch, tag or commit with this name.');

        $perPage = $this->perPage($request);
        $page = (int) ($data['page'] ?? 1);
        $commits = $commit === null ? [] : $git->commits($commit, $perPage + 1, ($page - 1) * $perPage);

        return CommitResource::collection($this->paginate($request, $commits, $perPage, $page));
    }

    /**
     * @param  'heads'|'tags'  $kind
     */
    private function refs(Request $request, Project $project, Repository $repository, string $kind): AnonymousResourceCollection
    {
        $this->projectRole($request, $project);

        $request->validate(['page' => ['integer', 'min:1', 'max:1000000']]);
        $perPage = $this->perPage($request, self::ALL);
        $page = $request->integer('page', 1);
        $all = array_map(
            fn (array $ref) => $ref + ($kind === 'heads' ? ['default' => $ref['name'] === $repository->default_branch] : []),
            $repository->git()->refList($kind),
        );

        return RefResource::collection($this->paginate($request, array_slice($all, ($page - 1) * $perPage, $perPage + 1), $perPage, $page));
    }

    /**
     * @param  list<array<string, mixed>>  $items  one more than a page, when there is a next one
     * @return Paginator<int, array<string, mixed>>
     */
    private function paginate(Request $request, array $items, int $perPage, int $page): Paginator
    {
        return (new Paginator($items, $perPage, $page, ['path' => $request->url()]))->withQueryString();
    }

    private function resource(Request $request, Project $project, Repository $repository): RepositoryResource
    {
        return new RepositoryResource($repository->setRelation('project', $this->mine($request, $project)));
    }

    /** The project as the person sees it, with their role on the pivot. An administrator can have none. */
    private function mine(Request $request, Project $project): Project
    {
        return $request->user()->projects()->find($project->id) ?? $project;
    }
}
