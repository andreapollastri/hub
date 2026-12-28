<?php

namespace App\Http\Controllers;

use App\Enums\FindingKind;
use App\Enums\FindingState;
use App\Models\Project;
use App\Models\Repository;
use App\Models\SecurityFinding;
use App\Services\Packages\Severity;
use App\Services\Security\SecurityScans;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The problems of security Hub found in the code: of all the projects of a
 * person, or of one repository.
 */
class SecurityController extends Controller
{
    private const PER_PAGE = 50;

    public function __construct(private readonly SecurityScans $scans) {}

    /** Every repository a person reads. */
    public function index(Request $request): Response
    {
        $projects = $request->user()->projects()->orderBy('name')->get(['projects.id', 'name', 'slug']);
        $project = $projects->firstWhere('slug', $request->query('project'));
        $repositories = Repository::whereIn('project_id', $project === null ? $projects->modelKeys() : [$project->id])->select('id');

        return Inertia::render('security/index', $this->findings($request, SecurityFinding::whereIn('repository_id', $repositories)) + [
            'projects' => $projects->map(fn (Project $project) => ['value' => $project->slug, 'label' => $project->name]),
            'project' => $project?->slug,
        ]);
    }

    public function show(Request $request, Project $project, Repository $repository): Response
    {
        $role = $this->projectRole($request, $project);
        $git = $repository->git();
        $head = $git->branchCommit($repository->default_branch);
        $scan = $head === null ? null : $this->scans->of($repository, $head);

        return Inertia::render('repositories/security', RepositoryController::shared($project, $repository, $role) + $this->findings($request, SecurityFinding::where('repository_id', $repository->id)) + [
            'scan' => $scan === null ? null : [
                'commit' => $head, 'running' => $scan->finished_at === null, 'at' => $scan->finished_at?->getTimestamp(), 'files' => $scan->files, 'remark' => $scan->remark, 'error' => $scan->error,
            ],
            'empty' => $head === null,
            'refuse_secrets' => $repository->refuse_secrets,
        ]);
    }

    public function scan(Request $request, Project $project, Repository $repository): RedirectResponse
    {
        $this->projectRole($request, $project, 'write');
        $this->scans->again($repository);

        return back();
    }

    public function update(Request $request, Project $project, Repository $repository): RedirectResponse
    {
        $this->projectRole($request, $project, 'manage');
        $request->validate(['refuse_secrets' => ['required', 'boolean']]);
        $this->scans->refuseSecrets($repository, $request->boolean('refuse_secrets'), $request->user());

        return back();
    }

    public function dismiss(Request $request, Project $project, Repository $repository, string $fingerprint): RedirectResponse
    {
        $this->projectRole($request, $project, 'manage');
        $this->scans->dismiss($repository, $fingerprint, $request->only('reason', 'note'), $request->user());

        return back();
    }

    public function reopen(Request $request, Project $project, Repository $repository, string $fingerprint): RedirectResponse
    {
        $this->projectRole($request, $project, 'manage');
        $this->scans->reopen($repository, $fingerprint, $request->user());

        return back();
    }

    /**
     * The list, with what is chosen above it.
     *
     * @param  Builder<SecurityFinding>  $query
     * @return array<string, mixed>
     */
    private function findings(Request $request, Builder $query): array
    {
        $state = FindingState::tryFrom((string) $request->query('state')) ?? FindingState::Open;
        $kind = FindingKind::tryFrom((string) $request->query('kind'));
        $query = SecurityScans::listed($query);
        $open = (clone $query)->where('state', FindingState::Open);
        $severities = (clone $open)->reorder()->toBase()->selectRaw('severity, count(*) as total')->groupBy('severity')->pluck('total', 'severity');
        $kinds = (clone $query)->where('state', $state)->reorder()->toBase()->selectRaw('kind, count(*) as total')->groupBy('kind')->pluck('total', 'kind');

        $page = $query->where('state', $state)->when($kind !== null, fn (Builder $query) => $query->where('kind', $kind))
            ->with(['repository.project:id,name,slug', 'decidedBy:id,name'])
            ->simplePaginate(self::PER_PAGE)->withQueryString();

        return [
            'findings' => collect($page->items())->map(fn (SecurityFinding $finding) => SecurityScans::present($finding) + ['repository' => $finding->repository->fullName(), 'branch' => $finding->repository->default_branch, 'can_decide' => (bool) $finding->repository->project->roleOf($request->user())?->canManage()]),
            'previous' => $page->previousPageUrl(),
            'next' => $page->nextPageUrl(),
            'severities' => collect(Severity::LEVELS)->reverse()->mapWithKeys(fn (string $severity) => [$severity => (int) ($severities[$severity] ?? 0)]),
            'kinds' => array_map(fn (FindingKind $kind) => ['value' => $kind->value, 'label' => $kind->label(), 'count' => (int) ($kinds[$kind->value] ?? 0)], FindingKind::cases()),
            'filters' => ['state' => $state->value, 'kind' => $kind?->value],
        ];
    }
}
