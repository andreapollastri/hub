<?php

namespace App\Http\Controllers\Api;

use App\Enums\FindingKind;
use App\Enums\FindingState;
use App\Models\Project;
use App\Models\Repository;
use App\Models\SecurityFinding;
use App\Services\Security\SecurityScans;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * The problems of security of the default branches.
 */
class SecurityController extends Controller
{
    public function __construct(private readonly SecurityScans $scans) {}

    /** In every repository the person reads. */
    public function everywhere(Request $request): AnonymousResourceCollection
    {
        return $this->list($request, SecurityFinding::whereIn('repository_id', Repository::whereIn('project_id', $request->user()->projects()->select('projects.id'))->select('id')));
    }

    public function findings(Request $request, Project $project, Repository $repository): AnonymousResourceCollection
    {
        $this->projectRole($request, $project);

        return $this->list($request, SecurityFinding::where('repository_id', $repository->id));
    }

    /** The last look at the default branch, and the rule about secrets. */
    public function show(Request $request, Project $project, Repository $repository): JsonResponse
    {
        $this->projectRole($request, $project);
        $head = $repository->git()->branchCommit((string) $repository->default_branch);
        $scan = $head === null ? null : $this->scans->of($repository, $head);
        $open = SecurityFinding::where('repository_id', $repository->id)->where('state', FindingState::Open)->whereNotNull('seen_at')->toBase()->selectRaw('severity, count(*) as total')->groupBy('severity')->pluck('total', 'severity');

        return $this->data([
            'scan' => $scan === null ? null : ['commit' => $head, 'running' => $scan->finished_at === null, 'finished_at' => $scan->finished_at?->getTimestamp(), 'files' => $scan->files, 'remark' => $scan->remark, 'error' => $scan->error],
            'open' => ['critical' => (int) $open->get('critical'), 'high' => (int) $open->get('high'), 'medium' => (int) $open->get('medium'), 'low' => (int) $open->get('low')],
            'refuse_secrets' => $repository->refuse_secrets,
        ]);
    }

    public function update(Request $request, Project $project, Repository $repository): JsonResponse
    {
        $this->projectRole($request, $project, 'manage');
        $request->validate(['refuse_secrets' => ['required', 'boolean']]);
        $this->scans->refuseSecrets($repository, $request->boolean('refuse_secrets'), $request->user());

        return $this->show($request, $project, $repository);
    }

    public function scan(Request $request, Project $project, Repository $repository): JsonResponse
    {
        $this->projectRole($request, $project, 'write');
        $this->scans->again($repository);

        return $this->show($request, $project, $repository)->setStatusCode(202);
    }

    public function dismiss(Request $request, Project $project, Repository $repository, string $fingerprint): JsonResponse
    {
        $this->projectRole($request, $project, 'manage');

        return $this->data(SecurityScans::present($this->scans->dismiss($repository, $fingerprint, $request->only('reason', 'note'), $request->user())));
    }

    public function reopen(Request $request, Project $project, Repository $repository, string $fingerprint): JsonResponse
    {
        $this->projectRole($request, $project, 'manage');

        return $this->data(SecurityScans::present($this->scans->reopen($repository, $fingerprint, $request->user())));
    }

    /** @param  Builder<SecurityFinding>  $query */
    private function list(Request $request, Builder $query): AnonymousResourceCollection
    {
        $data = $request->validate(['state' => [Rule::enum(FindingState::class)], 'kind' => [Rule::enum(FindingKind::class)]]);
        $page = SecurityScans::listed($query)->where('state', $data['state'] ?? FindingState::Open)
            ->when($data['kind'] ?? null, fn (Builder $findings, string $kind) => $findings->where('kind', $kind))
            ->with(['repository.project:id,name,slug', 'decidedBy:id,name'])->simplePaginate($this->perPage($request));

        return $this->page($page, fn (SecurityFinding $finding) => ['repository' => $finding->repository->fullName()] + SecurityScans::present($finding));
    }
}
