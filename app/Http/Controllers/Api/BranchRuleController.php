<?php

namespace App\Http\Controllers\Api;

use App\Models\Project;
use App\Models\Repository;
use App\Services\Git\BranchRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The rules of the protected branches: maintainers read them, owners write them. */
class BranchRuleController extends Controller
{
    private const FIELDS = ['pattern', 'push', 'merge', 'force', 'delete', 'approvals', 'pipeline', 'security'];

    public function __construct(private readonly BranchRules $rules) {}

    public function index(Request $request, Project $project, Repository $repository): JsonResponse
    {
        $request->user()->isAdmin() ? $this->ownsProject($request, $project) : $this->projectRole($request, $project, 'manage');

        return $this->data($repository->branchRules->map(BranchRules::present(...)));
    }

    public function store(Request $request, Project $project, Repository $repository): JsonResponse
    {
        $this->ownsProject($request, $project);

        return $this->data(BranchRules::present($this->rules->save($repository, null, $request->only(self::FIELDS), $request->user())), 201);
    }

    public function update(Request $request, Project $project, Repository $repository, int $rule): JsonResponse
    {
        $this->ownsProject($request, $project);
        $rule = $repository->branchRules()->findOrFail($rule);

        // What is not named stays as it is
        return $this->data(BranchRules::present($this->rules->save($repository, $rule, $request->only(self::FIELDS) + $rule->only(self::FIELDS), $request->user())));
    }

    public function destroy(Request $request, Project $project, Repository $repository, int $rule): Response
    {
        $this->ownsProject($request, $project);
        $this->rules->remove($repository, $repository->branchRules()->findOrFail($rule), $request->user());

        return response()->noContent();
    }
}
