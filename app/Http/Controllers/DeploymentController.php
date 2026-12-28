<?php

namespace App\Http\Controllers;

use App\Enums\DeploymentStatus;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Project;
use App\Models\Repository;
use App\Services\Deployments\Deployments;
use App\Services\Deployments\DeploymentView;
use App\Services\Deployments\Environments;
use App\Services\Pipelines\PipelineTrigger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Where the code runs, and how it got there.
 */
class DeploymentController extends Controller
{
    private const SHOWN = 50;

    public function __construct(private readonly Deployments $deployments, private readonly DeploymentView $view) {}

    /** The environments of all the projects of a person. */
    public function overview(Request $request): Response
    {
        $projects = $request->user()->projects()->orderBy('name')->get();
        $roles = $projects->mapWithKeys(fn (Project $project) => [$project->id => $project->roleOf($request->user())]);
        $project = $projects->firstWhere('slug', $request->query('project'));
        $repositories = Repository::whereIn('project_id', $project === null ? $projects->modelKeys() : [$project->id])->with('project')->orderBy('name')->get();
        $environments = Environment::whereIn('repository_id', $repositories->modelKeys())->whereNull('gone_at')->with('live.user:id,name')->orderBy('position')->get()->groupBy('repository_id');
        $waiting = Deployment::whereIn('repository_id', $repositories->modelKeys())->where('status', DeploymentStatus::Waiting)->with(DeploymentView::WITH)->select(DeploymentView::COLUMNS)->oldest('id')->get();

        return Inertia::render('deployments/index', [
            'repositories' => $repositories->filter(fn (Repository $repository) => $environments->has($repository->id))->map(fn (Repository $repository) => [
                'project' => $repository->project->only('name', 'slug'),
                'name' => $repository->name,
                'slug' => $repository->slug,
                'environments' => $environments[$repository->id]->map(fn (Environment $environment) => $this->view->environment($environment->setRelation('repository', $repository), $roles[$repository->project_id])),
            ])->values(),
            'waiting' => $waiting->map(fn (Deployment $deployment) => DeploymentView::summary($deployment) + [
                'repository' => $repositories->find($deployment->repository_id)->fullName(),
                'mine' => (bool) $roles[$repositories->find($deployment->repository_id)->project_id]?->canManage(),
            ]),
            'projects' => $projects->map(fn (Project $project) => ['value' => $project->slug, 'label' => $project->name]),
            'project' => $project?->slug,
        ]);
    }

    public function index(Request $request, Project $project, Repository $repository): Response
    {
        $role = $this->projectRole($request, $project);
        $environments = $repository->environments()->with('live.user:id,name', 'pausedBy:id,name')->get();
        $only = $environments->firstWhere('name', $request->query('environment'));
        $history = $repository->deployments()->with(DeploymentView::WITH)->select(DeploymentView::COLUMNS)->when($only !== null, fn ($query) => $query->where('environment_id', $only->id))->latest('id')->limit(self::SHOWN)->get();

        return Inertia::render('repositories/deployments', RepositoryController::shared($project, $repository, $role) + [
            'environments' => $environments->map(fn (Environment $environment) => $this->view->environment($environment->setRelation('repository', $repository), $role)),
            'deployments' => $history->map(DeploymentView::summary(...)),
            'environment' => $only?->name,
            'branches' => $role->canWrite() ? $repository->branches() : [],
            'servers' => $environments->isEmpty() && $role->canManage() ? Environments::serversOf($project) : [],
            'pipelines' => PipelineTrigger::enabled(),
            'file' => (string) config('hub.pipelines.file'),
        ]);
    }

    public function show(Request $request, Project $project, Repository $repository, int $number): Response
    {
        $role = $this->projectRole($request, $project);
        $deployment = $this->find($repository, $number);

        return Inertia::render('deployments/show', RepositoryController::shared($project, $repository, $role) + ['deployment' => DeploymentView::detail($deployment)]);
    }

    /** Send a commit to an environment by hand. */
    public function store(Request $request, Project $project, Repository $repository): RedirectResponse
    {
        $role = $this->projectRole($request, $project, 'write');
        $environment = $this->environment($repository, (string) $request->validate(['environment' => ['required', 'string']])['environment']);
        $deployment = $this->deployments->byHand($environment, $request->only('ref'), $request->user(), $role);

        return to_route('deployments.show', [$project, $repository, $deployment->number]);
    }

    public function approve(Request $request, Project $project, Repository $repository, int $number): RedirectResponse
    {
        $this->projectRole($request, $project, 'manage');
        $this->deployments->approve($this->find($repository, $number), $request->user());

        return back();
    }

    public function reject(Request $request, Project $project, Repository $repository, int $number): RedirectResponse
    {
        $this->projectRole($request, $project, 'manage');
        $this->deployments->reject($this->find($repository, $number), $request->only('note'), $request->user());

        return back();
    }

    public function cancel(Request $request, Project $project, Repository $repository, int $number): RedirectResponse
    {
        $this->projectRole($request, $project, 'write');
        $this->deployments->cancel($this->find($repository, $number), $request->user());

        return back();
    }

    public function rollback(Request $request, Project $project, Repository $repository, string $environment): RedirectResponse
    {
        $role = $this->projectRole($request, $project, 'write');
        $environment = $this->environment($repository, $environment);
        abort_unless(DeploymentView::mayGoBack($environment, $role), 403);
        $deployment = $this->deployments->rollback($environment, $request->user());

        return to_route('deployments.show', [$project, $repository, $deployment->number]);
    }

    /** Pause it, or ask for an approval whatever the file says. */
    public function update(Request $request, Project $project, Repository $repository, string $environment, Environments $environments): RedirectResponse
    {
        $this->projectRole($request, $project, 'manage');
        $environments->update($this->environment($repository, $environment), $request->only('always_ask', 'paused', 'why'), $request->user());

        return back();
    }

    /** Ask the server again what is there. */
    public function check(Request $request, Project $project, Repository $repository, string $environment, Environments $environments): RedirectResponse
    {
        $this->projectRole($request, $project, 'write');
        $environment = $this->environment($repository, $environment);
        $environment->isForPulls() ? $environments->look($environment) : $environments->refresh($environment);

        return back();
    }

    /** Create the application an environment names. */
    public function createApp(Request $request, Project $project, Repository $repository, string $environment, Environments $environments): RedirectResponse
    {
        $this->projectRole($request, $project, 'manage');
        $environments->createApp($this->environment($repository, $environment), $request->only('domain', 'php', 'database'), $request->user());

        return back();
    }

    private function environment(Repository $repository, string $name): Environment
    {
        return $repository->environments()->where('name', $name)->firstOrFail()->setRelation('repository', $repository);
    }

    private function find(Repository $repository, int $number): Deployment
    {
        return $repository->deployments()->with(DeploymentView::WITH)->where('number', $number)->firstOrFail()->setRelation('repository', $repository);
    }
}
