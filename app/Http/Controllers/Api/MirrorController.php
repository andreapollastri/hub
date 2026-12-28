<?php

namespace App\Http\Controllers\Api;

use App\Models\Project;
use App\Models\Repository;
use App\Services\Mirrors\GitMirrors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The copy of a repository on GitHub. The token goes in and never comes out. */
class MirrorController extends Controller
{
    public function __construct(private readonly GitMirrors $mirrors) {}

    public function show(Request $request, Project $project, Repository $repository): JsonResponse
    {
        $this->projectRole($request, $project, 'manage');

        return $this->data(GitMirrors::present($repository->mirror()->with('createdBy:id,name')->firstOrFail()));
    }

    /** What is not named stays as it is: a list of branches that got lost would send all of them. */
    public function update(Request $request, Project $project, Repository $repository): JsonResponse
    {
        $this->projectRole($request, $project, 'manage');
        $now = $repository->mirror()->first()?->only('url', 'branches', 'tags') ?? [];
        $this->mirrors->save($repository, $request->only('url', 'token', 'branches', 'tags') + $now, $request->user());

        return $this->show($request, $project, $repository);
    }

    /** Do it now, and with "overwrite" also where somebody else pushed. */
    public function sync(Request $request, Project $project, Repository $repository): JsonResponse
    {
        $this->projectRole($request, $project, 'manage');
        $mirror = $repository->mirror()->firstOrFail();
        $request->boolean('overwrite') ? $this->mirrors->overwrite($mirror, $request->user()) : $this->mirrors->ask($mirror);

        return $this->show($request, $project, $repository)->setStatusCode(202);
    }

    public function destroy(Request $request, Project $project, Repository $repository): Response
    {
        $this->projectRole($request, $project, 'manage');
        $this->mirrors->remove($repository->mirror()->firstOrFail(), $request->user());

        return response()->noContent();
    }
}
