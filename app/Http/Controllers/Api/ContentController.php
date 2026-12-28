<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\RepositoryController as Pages;
use App\Http\Resources\CommitResource;
use App\Models\PipelineRun;
use App\Models\Project;
use App\Models\Repository;
use App\Services\Audit\AuditLog;
use App\Services\Git\Diff;
use App\Services\Git\FileEditor;
use App\Services\Git\GitRepository;
use App\Services\PullRequests\PullRequestView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The files of a repository, and what its commits changed in them.
 */
class ContentController extends Controller
{
    /** What a patch holds at most. */
    private const PATCH = 3 * 1024 * 1024;

    /** A directory or a file: ?ref=, the default branch without it. */
    public function show(Request $request, Project $project, Repository $repository, string $path = ''): JsonResponse
    {
        $this->projectRole($request, $project);
        $git = $repository->git();
        $commit = $this->commit($request, $repository, 'ref');
        $path = GitRepository::normalizePath($path) ?? abort(404);
        $entries = $git->tree($commit, $path);

        if ($entries !== null) {
            return $this->data(['type' => 'tree', 'path' => $path, 'commit' => $commit, 'entries' => array_map(fn (array $entry) => array_intersect_key($entry, array_flip(['name', 'path', 'type', 'size', 'sha'])), $entries)]);
        }

        $blob = $git->blob($commit, $path) ?? abort(404);

        return $this->data(['type' => 'blob', 'path' => $path, 'commit' => $commit, ...$blob]);
    }

    /**
     * Commit a file, new or changed. The branch is made when it does not
     * exist, from another one.
     */
    public function update(Request $request, Project $project, Repository $repository, string $path, FileEditor $files): JsonResponse
    {
        $role = $this->projectRole($request, $project, 'write');
        $data = $request->validate([
            'content' => ['present', 'nullable', 'string'],
            'encoding' => ['in:text,base64'],
            'message' => ['required', 'string', 'max:200'],
            'branch' => ['string', 'max:120'],
            'from' => ['string', 'max:200'],
            // Only if the branch still is there, for who has read the file before
            'base' => ['nullable', 'regex:/^[0-9a-f]{40,64}$/'],
            'allow_secrets' => ['boolean'],
        ]);
        $path = GitRepository::normalizePath($path) ?: throw ValidationException::withMessages(['path' => 'This is not the path of a file.']);
        $content = ($data['encoding'] ?? 'text') === 'base64' ? base64_decode((string) $data['content'], true) : (string) $data['content'];

        if ($content === false || strlen($content) > (int) config('hub.max_blob_bytes')) {
            throw ValidationException::withMessages(['content' => $content === false ? 'This is not base64.' : 'This is too large: push it with Git.']);
        }

        $git = $repository->git();
        $branches = $git->branches();
        $branch = $data['branch'] ?? (string) $repository->default_branch;
        $new = $branches !== [] && ! in_array($branch, $branches, true);
        $base = $branches === [] ? null : ($data['base'] ?? $git->branchCommit($new ? ($data['from'] ?? (string) $repository->default_branch) : $branch));

        if ($branches !== [] && ($base === null || $git->resolveCommit($base) !== $base)) {
            throw ValidationException::withMessages(isset($data['base']) ? ['base' => 'There is no such commit.'] : ['from' => 'There is no such branch.']);
        }

        if ($base !== null && $git->tree($base, $path) !== null) {
            throw ValidationException::withMessages(['path' => 'This is a directory.']);
        }

        $was = $base === null ? null : ($git->blob($base, $path)['content'] ?? null);
        $commit = $files->commit($repository, $role, $request->user(), $branch, $base, $new, $path, $was, $content, $data['message'], $request->boolean('allow_secrets'));

        return $this->data(['branch' => $branch, 'path' => $path, 'commit' => $commit], $was === null ? 201 : 200);
    }

    /** One commit, with what it changed. */
    public function changes(Request $request, Project $project, Repository $repository, string $sha): JsonResponse
    {
        $this->projectRole($request, $project);
        $git = $repository->git();
        $commit = $git->resolveCommit($sha);
        abort_if($commit === null || ! str_starts_with($commit, $sha), 404);

        return $this->data(CommitResource::make($git->lastCommit($commit))->toArray($request) + [
            'message' => mb_scrub($git->message($commit), 'UTF-8'),
            'pipeline' => PullRequestView::pipeline(PipelineRun::where('repository_id', $repository->id)->where('commit_sha', $commit)->latest('id')->first()),
            ...self::between($git, $git->parentOf($commit), $commit),
        ]);
    }

    /** What a branch would bring to another one: ?source=&target=, the default branch without a target. */
    public function compare(Request $request, Project $project, Repository $repository): JsonResponse
    {
        $this->projectRole($request, $project);
        $git = $repository->git();
        $head = $this->commit($request, $repository, 'source', required: true);
        $target = $this->commit($request, $repository, 'target');
        $base = $git->mergeBase($target, $head) ?? throw ValidationException::withMessages(['source' => 'The two have no commit in common.']);

        return $this->data([
            'base' => $base,
            'head' => $head,
            'commits' => array_map(fn (array $commit) => CommitResource::make($commit)->toArray($request), $git->commitsBetween($base, $head, 250)),
            ...self::between($git, $base, $head),
        ]);
    }

    /** A branch, a tag or a commit as a ZIP: ?ref=. */
    public function archive(Request $request, Project $project, Repository $repository, AuditLog $audit): StreamedResponse
    {
        return app(Pages::class)->archive($request, $project, $repository, (string) $request->query('ref', (string) $repository->default_branch), $audit);
    }

    /**
     * The files that changed and the patch, as Git writes it.
     *
     * @return array<string, mixed>
     */
    public static function between(GitRepository $git, string $from, string $to): array
    {
        $diff = Diff::between($git, $from, $to);
        [$patch, $whole] = $git->patch($from, $to, self::PATCH);

        return [
            'files_count' => $diff['files_count'],
            'additions' => $diff['additions'],
            'deletions' => $diff['deletions'],
            'files' => array_map(fn (array $file) => array_intersect_key($file, array_flip(['path', 'old_path', 'status', 'additions', 'deletions', 'binary'])), $diff['files']),
            'patch' => mb_scrub($patch, 'UTF-8'),
            // Whether the patch and the files are all there
            'complete' => $whole && ! $diff['cut'],
        ];
    }

    private function commit(Request $request, Repository $repository, string $field, bool $required = false): string
    {
        $name = $request->validate([$field => [$required ? 'required' : 'nullable', 'string', 'max:255']])[$field] ?? null;

        return $repository->git()->resolveCommit($name ?? (string) $repository->default_branch) ?? abort(404, 'There is no branch, tag or commit with this name.');
    }
}
