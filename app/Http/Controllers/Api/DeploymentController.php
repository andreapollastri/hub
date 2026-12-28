<?php

namespace App\Http\Controllers\Api;

use App\Enums\DeploymentStatus;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Project;
use App\Models\Repository;
use App\Services\Deployments\Deployments;
use App\Services\Deployments\DeploymentView;
use App\Services\Deployments\Environments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Where the code runs, and how it got there.
 */
class DeploymentController extends Controller
{
    public function __construct(private readonly Deployments $deployments, private readonly DeploymentView $view, private readonly Environments $environments) {}

    /** The environments of all the projects of a person. */
    public function everywhere(Request $request): JsonResponse
    {
        $projects = $request->user()->projects()->get()->keyBy('id');
        $environments = Environment::whereNull('gone_at')->with(['repository', 'live.user:id,name', 'pausedBy:id,name'])
            ->whereIn('repository_id', Repository::whereIn('project_id', $projects->keys())->select('id'))->orderBy('repository_id')->orderBy('position')->limit(self::ALL)->get();

        return $this->data($environments->map(function (Environment $environment) use ($projects, $request) {
            $environment->repository->setRelation('project', $project = $projects[$environment->repository->project_id]);

            return ['repository' => $environment->repository->fullName()] + $this->view->environment($environment, $project->roleOf($request->user()));
        }));
    }

    public function environments(Request $request, Project $project, Repository $repository): JsonResponse
    {
        $role = $this->projectRole($request, $project);

        return $this->data($repository->environments()->with('live.user:id,name', 'pausedBy:id,name')->get()->map(fn (Environment $environment) => $this->view->environment($environment->setRelation('repository', $repository), $role)));
    }

    /** Pause it, or ask for an approval whatever the file says. */
    public function update(Request $request, Project $project, Repository $repository, string $environment): JsonResponse
    {
        $this->projectRole($request, $project, 'manage');
        $this->environments->update($this->environment($repository, $environment), $request->only('always_ask', 'paused', 'why'), $request->user());

        return $this->shows($request, $project, $repository, $environment);
    }

    /** Ask the server again what is there. */
    public function check(Request $request, Project $project, Repository $repository, string $environment): JsonResponse
    {
        $this->projectRole($request, $project, 'write');
        $model = $this->environment($repository, $environment);
        $model->isForPulls() ? $this->environments->look($model) : $this->environments->refresh($model);

        return $this->shows($request, $project, $repository, $environment);
    }

    /** Create the application an environment names. */
    public function createApp(Request $request, Project $project, Repository $repository, string $environment): JsonResponse
    {
        $this->projectRole($request, $project, 'manage');
        $this->environments->createApp($this->environment($repository, $environment), $request->only('domain', 'php', 'database'), $request->user());

        return $this->shows($request, $project, $repository, $environment)->setStatusCode(202);
    }

    public function rollback(Request $request, Project $project, Repository $repository, string $environment): JsonResponse
    {
        $role = $this->projectRole($request, $project, 'write');
        $model = $this->environment($repository, $environment);
        abort_unless(DeploymentView::mayGoBack($model, $role), 403);

        return $this->deployment($repository, $this->deployments->rollback($model, $request->user())->number, 201);
    }

    /** The newest first: ?environment= and ?status= keep some of them. */
    public function index(Request $request, Project $project, Repository $repository): AnonymousResourceCollection
    {
        $this->projectRole($request, $project);
        $data = $request->validate(['environment' => ['string', 'max:60'], 'status' => [Rule::enum(DeploymentStatus::class)]]);
        $page = $repository->deployments()->with(DeploymentView::WITH)->select(DeploymentView::COLUMNS)
            ->when($data['environment'] ?? null, fn ($deployments, string $name) => $deployments->whereIn('environment_id', $repository->environments()->reorder()->where('name', $name)->select('id')))
            ->when($data['status'] ?? null, fn ($deployments, string $status) => $deployments->where('status', $status))
            ->latest('id')->simplePaginate($this->perPage($request));

        return $this->page($page, fn (Deployment $deployment) => DeploymentView::summary($deployment) + ['html_url' => $deployment->setRelation('repository', $repository)->url()]);
    }

    /** Send a commit to an environment by hand. */
    public function store(Request $request, Project $project, Repository $repository): JsonResponse
    {
        $role = $this->projectRole($request, $project, 'write');
        $environment = $repository->environments()->firstWhere('name', $request->validate(['environment' => ['required', 'string']])['environment']) ?? abort(404, 'There is no such environment.');

        return $this->deployment($repository, $this->deployments->byHand($environment->setRelation('repository', $repository), $request->only('ref'), $request->user(), $role)->number, 201);
    }

    public function show(Request $request, Project $project, Repository $repository, int $number): JsonResponse
    {
        $this->projectRole($request, $project);

        return $this->deployment($repository, $number);
    }

    public function approve(Request $request, Project $project, Repository $repository, int $number): JsonResponse
    {
        $this->projectRole($request, $project, 'manage');
        $this->deployments->approve($this->find($repository, $number), $request->user());

        return $this->deployment($repository, $number);
    }

    public function reject(Request $request, Project $project, Repository $repository, int $number): JsonResponse
    {
        $this->projectRole($request, $project, 'manage');
        $this->deployments->reject($this->find($repository, $number), $request->only('note'), $request->user());

        return $this->deployment($repository, $number);
    }

    public function cancel(Request $request, Project $project, Repository $repository, int $number): JsonResponse
    {
        $this->projectRole($request, $project, 'write');
        $this->deployments->cancel($this->find($repository, $number), $request->user());

        return $this->deployment($repository, $number);
    }

    private function deployment(Repository $repository, int $number, int $status = 200): JsonResponse
    {
        $deployment = $this->find($repository, $number);

        return $this->data(DeploymentView::detail($deployment) + ['html_url' => $deployment->url()], $status);
    }

    private function find(Repository $repository, int $number): Deployment
    {
        return $repository->deployments()->with(DeploymentView::WITH)->where('number', $number)->firstOrFail()->setRelation('repository', $repository);
    }

    private function environment(Repository $repository, string $name): Environment
    {
        return $repository->environments()->where('name', $name)->firstOrFail()->setRelation('repository', $repository);
    }

    private function shows(Request $request, Project $project, Repository $repository, string $name): JsonResponse
    {
        return $this->data($this->view->environment($this->environment($repository, $name), $this->projectRole($request, $project)));
    }
}
