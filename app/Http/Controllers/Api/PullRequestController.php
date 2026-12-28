<?php

namespace App\Http\Controllers\Api;

use App\Enums\PullRequestStatus;
use App\Http\Resources\CommitResource;
use App\Models\PipelineRun;
use App\Models\Project;
use App\Models\PullRequest;
use App\Models\PullRequestComment;
use App\Models\Repository;
use App\Services\Deployments\DeploymentView;
use App\Services\PullRequests\PullRequests;
use App\Services\PullRequests\PullRequestView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * The pull requests of a repository.
 */
class PullRequestController extends Controller
{
    public function __construct(private readonly PullRequests $pulls) {}

    /** The open ones, or the ones with another ?status=. */
    public function index(Request $request, Project $project, Repository $repository): AnonymousResourceCollection
    {
        $this->projectRole($request, $project);
        $data = $request->validate(['status' => ['in:open,merged,closed,all'], 'source' => ['string', 'max:200'], 'target' => ['string', 'max:200']]);
        $status = $data['status'] ?? 'open';
        $page = $repository->pullRequests()->chaperone('repository')->with('author:id,name')
            ->when($status !== 'all', fn ($pulls) => $pulls->where('status', PullRequestStatus::from($status)))
            ->when($data['source'] ?? null, fn ($pulls, string $source) => $pulls->where('source', $source))
            ->when($data['target'] ?? null, fn ($pulls, string $target) => $pulls->where('target', $target))
            ->latest('number')->simplePaginate($this->perPage($request));
        $runs = PipelineRun::where('repository_id', $repository->id)->whereIn('commit_sha', $page->pluck('head_sha'))->orderBy('id')->get()->keyBy('commit_sha');

        return $this->page($page, fn (PullRequest $pull) => PullRequestView::summary($pull) + ['head_sha' => $pull->head_sha, 'pipeline' => PullRequestView::pipeline($runs->get($pull->head_sha)), 'html_url' => $pull->url()]);
    }

    public function store(Request $request, Project $project, Repository $repository): JsonResponse
    {
        $this->projectRole($request, $project, 'write');
        $pull = $this->pulls->open($repository, $request->user(), $request->only('title', 'description', 'source', 'target', 'draft', 'reviewers'));

        return $this->shows($request, $project, $repository, $pull->number, 201);
    }

    public function show(Request $request, Project $project, Repository $repository, int $number): JsonResponse
    {
        return $this->shows($request, $project, $repository, $number);
    }

    public function update(Request $request, Project $project, Repository $repository, int $number): JsonResponse
    {
        $this->pulls->update($this->find($request, $project, $repository, $number), $request->user(), $request->only('title', 'description', 'target', 'draft'));

        return $this->shows($request, $project, $repository, $number);
    }

    /** Close it, or open it again. */
    public function state(Request $request, Project $project, Repository $repository, int $number): JsonResponse
    {
        $pull = $this->find($request, $project, $repository, $number);
        $request->validate(['open' => ['required', 'boolean']]);
        $request->boolean('open') ? $this->pulls->reopen($pull, $request->user()) : $this->pulls->close($pull, $request->user());

        return $this->shows($request, $project, $repository, $number);
    }

    public function reviewers(Request $request, Project $project, Repository $repository, int $number): JsonResponse
    {
        $pull = $this->find($request, $project, $repository, $number);
        $data = $request->validate(['reviewers' => ['present', 'array', 'max:20'], 'reviewers.*' => ['integer']]);
        $this->pulls->askReviewers($pull, $data['reviewers'], $request->user());

        return $this->shows($request, $project, $repository, $number);
    }

    public function review(Request $request, Project $project, Repository $repository, int $number): JsonResponse
    {
        $pull = $this->find($request, $project, $repository, $number);
        // Without a commit it is about the newest one
        $this->pulls->review($pull, $request->user(), $request->only('verdict', 'body', 'head_sha') + ['head_sha' => $pull->head_sha]);

        return $this->shows($request, $project, $repository, $number, 201);
    }

    /** What happened and what was said, in the order it was. */
    public function timeline(Request $request, Project $project, Repository $repository, int $number): JsonResponse
    {
        return $this->data($this->view($request, $project, $this->find($request, $project, $repository, $number))->timeline());
    }

    /** The conversations, each with its answers. */
    public function comments(Request $request, Project $project, Repository $repository, int $number): JsonResponse
    {
        return $this->data($this->view($request, $project, $this->find($request, $project, $repository, $number))->threads());
    }

    public function comment(Request $request, Project $project, Repository $repository, int $number): JsonResponse
    {
        $pull = $this->find($request, $project, $repository, $number);
        $comment = $this->pulls->comment($pull, $request->user(), $request->only('body', 'thread_id', 'path', 'side', 'line', 'head_sha') + ['head_sha' => $pull->head_sha]);

        return $this->thread($request, $project, $pull, $comment, 201);
    }

    public function editComment(Request $request, Project $project, Repository $repository, int $number, int $comment): JsonResponse
    {
        [$pull, $model] = $this->findComment($request, $project, $repository, $number, $comment);
        $this->pulls->editComment($model, $request->user(), $request->input('body'));

        return $this->thread($request, $project, $pull, $model);
    }

    public function deleteComment(Request $request, Project $project, Repository $repository, int $number, int $comment): Response
    {
        [, $model] = $this->findComment($request, $project, $repository, $number, $comment);
        $this->pulls->deleteComment($model, $request->user());

        return response()->noContent();
    }

    public function resolve(Request $request, Project $project, Repository $repository, int $number, int $comment): JsonResponse
    {
        $request->validate(['resolved' => ['required', 'boolean']]);
        [$pull, $model] = $this->findComment($request, $project, $repository, $number, $comment);
        $this->pulls->resolve($model, $request->user(), $request->boolean('resolved'));

        return $this->thread($request, $project, $pull, $model);
    }

    public function commits(Request $request, Project $project, Repository $repository, int $number): JsonResponse
    {
        $pull = $this->find($request, $project, $repository, $number);

        return $this->data(array_map(fn (array $commit) => CommitResource::make($commit)->toArray($request), $repository->git()->commitsBetween($pull->base_sha, $pull->head_sha, 250)));
    }

    public function changes(Request $request, Project $project, Repository $repository, int $number): JsonResponse
    {
        $pull = $this->find($request, $project, $repository, $number);

        return $this->data(ContentController::between($repository->git(), $pull->base_sha, $pull->head_sha));
    }

    public function merge(Request $request, Project $project, Repository $repository, int $number): JsonResponse
    {
        $pull = $this->find($request, $project, $repository, $number);
        $this->pulls->merge($pull, $request->user(), $request->only('method', 'head_sha', 'delete_branch') + ['head_sha' => $pull->head_sha]);

        return $this->shows($request, $project, $repository, $number);
    }

    public function deleteBranch(Request $request, Project $project, Repository $repository, int $number): Response
    {
        $this->pulls->deleteBranch($this->find($request, $project, $repository, $number), $request->user());

        return response()->noContent();
    }

    private function shows(Request $request, Project $project, Repository $repository, int $number, int $status = 200): JsonResponse
    {
        $pull = $this->find($request, $project, $repository, $number);
        $view = $this->view($request, $project, $pull);

        return $this->data($view->head() + [
            'html_url' => $pull->url(),
            'pipeline' => PullRequestView::pipeline($pull->pipeline()),
            'reviewers' => $view->reviewers(),
            // What it waits for, and whether this person can merge it
            'merge' => $view->merge($this->pulls),
            'preview' => DeploymentView::preview($pull),
        ], $status);
    }

    private function thread(Request $request, Project $project, PullRequest $pull, PullRequestComment $comment, int $status = 200): JsonResponse
    {
        $id = $comment->thread_id ?? $comment->id;

        return $this->data(collect($this->view($request, $project, $pull)->threads())->firstWhere('id', $id) ?? [], $status);
    }

    private function view(Request $request, Project $project, PullRequest $pull): PullRequestView
    {
        return new PullRequestView($pull, $request->user(), $this->projectRole($request, $project));
    }

    private function find(Request $request, Project $project, Repository $repository, int $number): PullRequest
    {
        $this->projectRole($request, $project);

        return $repository->setRelation('project', $project)->pullRequest($number);
    }

    /** @return array{0: PullRequest, 1: PullRequestComment} */
    private function findComment(Request $request, Project $project, Repository $repository, int $number, int $comment): array
    {
        $pull = $this->find($request, $project, $repository, $number);

        return [$pull, $pull->comments()->findOrFail($comment)->setRelation('pullRequest', $pull)];
    }
}
