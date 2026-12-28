<?php

namespace App\Http\Controllers;

use App\Enums\PullRequestStatus;
use App\Models\PipelineRun;
use App\Models\Project;
use App\Models\PullRequest;
use App\Models\PullRequestComment;
use App\Models\Repository;
use App\Models\User;
use App\Services\Deployments\DeploymentView;
use App\Services\Git\Diff;
use App\Services\PullRequests\PullRequests;
use App\Services\PullRequests\PullRequestView;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The pull requests of a repository: the list, a new one, and the page of
 * one with its conversation, its commits and its changes.
 */
class PullRequestController extends Controller
{
    private const PER_PAGE = 30;

    public function __construct(private readonly PullRequests $pulls) {}

    public function index(Request $request, Project $project, Repository $repository): Response
    {
        $role = $this->projectRole($request, $project);
        $status = PullRequestStatus::tryFrom((string) $request->query('status')) ?? PullRequestStatus::Open;
        $page = $repository->pullRequests()->with('author:id,name')->where('status', $status)
            ->orderByDesc($status === PullRequestStatus::Open ? 'number' : 'finished_at')->paginate(self::PER_PAGE)->withQueryString();
        $runs = PipelineRun::where('repository_id', $repository->id)->whereIn('commit_sha', $page->pluck('head_sha'))->orderBy('id')->get()->keyBy('commit_sha');
        $counts = $repository->pullRequests()->toBase()->groupBy('status')->selectRaw('status, count(*) as total')->pluck('total', 'status');

        return Inertia::render('pulls/index', RepositoryController::shared($project, $repository, $role) + [
            'status' => $status->value,
            'counts' => ['open' => (int) $counts->get('open'), 'merged' => (int) $counts->get('merged'), 'closed' => (int) $counts->get('closed')],
            'pulls' => $page->getCollection()->map(fn (PullRequest $pull) => PullRequestView::summary($pull) + ['pipeline' => PullRequestView::pipeline($runs->get($pull->head_sha))]),
            'older' => $page->nextPageUrl(),
            'newer' => $page->previousPageUrl(),
        ]);
    }

    /** Two branches to compare, and what one would bring to the other. */
    public function create(Request $request, Project $project, Repository $repository): Response
    {
        $role = $this->projectRole($request, $project, 'write');
        $git = $repository->git();
        $branches = $repository->branches();
        $pick = fn (string $name, ?string $else) => in_array($request->query($name), $branches, true) ? $request->query($name) : $else;
        $target = $pick('target', in_array($repository->default_branch, $branches, true) ? $repository->default_branch : ($branches[0] ?? null));
        $source = $pick('source', null);
        $compared = null;

        if ($source !== null && $target !== null && $source !== $target) {
            $head = (string) $git->branchCommit($source);
            $base = $git->mergeBase((string) $git->branchCommit($target), $head);
            $commits = $base === null ? [] : $git->commitsBetween($base, $head, 100);
            $existing = $repository->pullRequests()->where('status', PullRequestStatus::Open)->where('source', $source)->where('target', $target)->value('number');

            $compared = [
                'related' => $base !== null,
                'existing' => $existing,
                'commits' => $commits,
                'diff' => $base === null ? null : Diff::between($git, $base, $head),
                // One commit says it all; more of them have the name of the branch in common
                'title' => count($commits) === 1 ? $commits[0]['subject'] : ucfirst(trim((string) preg_replace('/[-_]+/', ' ', basename($source)))),
            ];
        }

        return Inertia::render('pulls/create', RepositoryController::shared($project, $repository, $role) + [
            'branches' => $branches,
            'source' => $source,
            'target' => $target,
            'compared' => $compared,
            'people' => $this->people($project, $request->user()),
        ]);
    }

    public function store(Request $request, Project $project, Repository $repository): RedirectResponse
    {
        $this->projectRole($request, $project, 'write');
        $pull = $this->pulls->open($repository, $request->user(), $request->only('title', 'description', 'source', 'target', 'draft', 'reviewers'));

        return to_route('pulls.show', [$project, $repository, $pull->number]);
    }

    public function show(Request $request, Project $project, Repository $repository, int $number, string $tab = 'conversation'): Response
    {
        $role = $this->projectRole($request, $project);
        $pull = $repository->pullRequest($number);
        $view = new PullRequestView($pull, $request->user(), $role);

        return Inertia::render('pulls/show', RepositoryController::shared($project, $repository, $role) + [
            'tab' => $tab,
            'pull' => $view->head(),
            'preview' => DeploymentView::preview($pull),
            'pipeline' => ($run = $pull->pipeline()) === null ? null : PullRequestView::pipeline($run) + ['notes' => $run->notes()->count()],
            'may' => [
                'edit' => $role->canManage() || ($role->canWrite() && $pull->user_id === $request->user()->id),
                'review' => $role->canWrite() && $pull->user_id !== $request->user()->id,
            ],
        ] + match ($tab) {
            'commits' => ['commits' => $repository->git()->commitsBetween($pull->base_sha, $pull->head_sha, 250)],
            'changes' => [
                'diff' => Diff::between($repository->git(), $pull->base_sha, $pull->head_sha, $request->query('file')),
                'only' => $request->query('file'),
                'threads' => $view->threads(onLines: true),
                'notes' => $view->notes(),
            ],
            default => [
                'timeline' => $view->timeline(),
                'merge' => $view->merge($this->pulls),
                'reviewers' => $view->reviewers(),
                'people' => $role->canWrite() ? $this->people($project, $pull->author) : [],
                'branches' => $pull->isOpen() && $role->canWrite() ? $repository->branches() : [],
            ],
        });
    }

    public function update(Request $request, Project $project, Repository $repository, int $number): RedirectResponse
    {
        $pull = $this->find($request, $project, $repository, $number);
        $this->pulls->update($pull, $request->user(), $request->only('title', 'description', 'target', 'draft'));

        return back();
    }

    public function state(Request $request, Project $project, Repository $repository, int $number): RedirectResponse
    {
        $pull = $this->find($request, $project, $repository, $number);
        $request->validate(['open' => ['required', 'boolean']]);
        $request->boolean('open') ? $this->pulls->reopen($pull, $request->user()) : $this->pulls->close($pull, $request->user());

        return back();
    }

    public function reviewers(Request $request, Project $project, Repository $repository, int $number): RedirectResponse
    {
        $pull = $this->find($request, $project, $repository, $number);
        $data = $request->validate(['reviewers' => ['array', 'max:20'], 'reviewers.*' => ['integer']]);
        $this->pulls->askReviewers($pull, $data['reviewers'] ?? [], $request->user());

        return back();
    }

    public function review(Request $request, Project $project, Repository $repository, int $number): RedirectResponse
    {
        $pull = $this->find($request, $project, $repository, $number);
        $this->pulls->review($pull, $request->user(), $request->only('verdict', 'body', 'head_sha'));

        return to_route('pulls.show', [$project, $repository, $number]);
    }

    public function comment(Request $request, Project $project, Repository $repository, int $number): RedirectResponse
    {
        $pull = $this->find($request, $project, $repository, $number);
        $this->pulls->comment($pull, $request->user(), $request->only('body', 'thread_id', 'path', 'side', 'line', 'head_sha'));

        return back();
    }

    public function editComment(Request $request, Project $project, Repository $repository, int $number, int $comment): RedirectResponse
    {
        $this->pulls->editComment($this->findComment($request, $project, $repository, $number, $comment), $request->user(), $request->input('body'));

        return back();
    }

    public function deleteComment(Request $request, Project $project, Repository $repository, int $number, int $comment): RedirectResponse
    {
        $this->pulls->deleteComment($this->findComment($request, $project, $repository, $number, $comment), $request->user());

        return back();
    }

    public function resolve(Request $request, Project $project, Repository $repository, int $number, int $comment): RedirectResponse
    {
        $request->validate(['resolved' => ['required', 'boolean']]);
        $this->pulls->resolve($this->findComment($request, $project, $repository, $number, $comment), $request->user(), $request->boolean('resolved'));

        return back();
    }

    public function merge(Request $request, Project $project, Repository $repository, int $number): RedirectResponse
    {
        $pull = $this->find($request, $project, $repository, $number);
        $this->pulls->merge($pull, $request->user(), $request->only('method', 'head_sha', 'delete_branch'));

        return to_route('pulls.show', [$project, $repository, $number]);
    }

    public function deleteBranch(Request $request, Project $project, Repository $repository, int $number): RedirectResponse
    {
        $this->pulls->deleteBranch($this->find($request, $project, $repository, $number), $request->user());

        return back();
    }

    private function find(Request $request, Project $project, Repository $repository, int $number): PullRequest
    {
        $this->projectRole($request, $project);

        return $repository->setRelation('project', $project)->pullRequest($number);
    }

    private function findComment(Request $request, Project $project, Repository $repository, int $number, int $comment): PullRequestComment
    {
        $pull = $this->find($request, $project, $repository, $number);

        return $pull->comments()->findOrFail($comment)->setRelation('pullRequest', $pull);
    }

    /**
     * Who can be asked to look at a pull request of this person.
     *
     * @return list<array{id: int, name: string}>
     */
    private function people(Project $project, ?User $author): array
    {
        return $project->members()->wherePivot('role', '!=', 'reporter')->whereNull('suspended_at')->where('users.id', '!=', $author->id ?? 0)->orderBy('name')->get()
            ->map(fn (User $user) => $user->only('id', 'name'))->all();
    }
}
