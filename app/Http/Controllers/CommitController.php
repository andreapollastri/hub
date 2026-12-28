<?php

namespace App\Http\Controllers;

use App\Models\PipelineRun;
use App\Models\Project;
use App\Models\Repository;
use App\Services\Git\Diff;
use App\Services\PullRequests\PullRequestView;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The history of a branch, and what one commit changed.
 */
class CommitController extends Controller
{
    private const PER_PAGE = 50;

    public function index(Request $request, Project $project, Repository $repository, string $ref): Response
    {
        $role = $this->projectRole($request, $project);
        $git = $repository->git();
        $commit = $git->resolveCommit($ref);
        abort_if($commit === null, 404);

        $page = max(1, min(10000, $request->integer('page', 1)));
        $commits = $git->commits($commit, self::PER_PAGE + 1, ($page - 1) * self::PER_PAGE);
        $runs = PipelineRun::where('repository_id', $repository->id)->whereIn('commit_sha', array_column($commits, 'sha'))->orderBy('id')->get()->keyBy('commit_sha');

        return Inertia::render('repositories/commits', RepositoryController::shared($project, $repository, $role) + [
            'branches' => $git->branches(),
            'revision' => $ref,
            'commits' => array_map(fn (array $row) => $row + ['pipeline' => PullRequestView::pipeline($runs->get($row['sha']))], array_slice($commits, 0, self::PER_PAGE)),
            'page' => $page,
            'more' => count($commits) > self::PER_PAGE,
        ]);
    }

    public function show(Request $request, Project $project, Repository $repository, string $sha): Response
    {
        $role = $this->projectRole($request, $project);
        $git = $repository->git();
        $commit = $git->resolveCommit($sha);
        abort_if($commit === null || ! str_starts_with($commit, $sha), 404);

        return Inertia::render('repositories/commit', RepositoryController::shared($project, $repository, $role) + [
            'commit' => $git->lastCommit($commit),
            'message' => mb_scrub($git->message($commit), 'UTF-8'),
            'diff' => Diff::between($git, $git->parentOf($commit), $commit, $request->query('file')),
            'only' => $request->query('file'),
            'pipeline' => PullRequestView::pipeline(PipelineRun::where('repository_id', $repository->id)->where('commit_sha', $commit)->latest('id')->first()),
        ]);
    }
}
