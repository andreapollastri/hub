<?php

namespace App\Services\PullRequests;

use App\Enums\AuditAction;
use App\Enums\ProjectRole;
use App\Enums\PullRequestStatus;
use App\Enums\ReviewVerdict;
use App\Events\PullRequestChanged;
use App\Models\PullRequest;
use App\Models\PullRequestComment;
use App\Models\PullRequestReview;
use App\Models\Repository;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Git\Diff;
use App\Services\Git\GitRepository;
use App\Services\Git\PushRecorder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Opens, discusses and merges pull requests, for the pages and the API.
 * Whoever calls it has already checked that the person may read the
 * repository; what a role cannot do is refused here.
 */
final class PullRequests
{
    /** Open ones a repository can have. */
    public const LIMIT = 300;

    public function __construct(private readonly AuditLog $audit) {}

    /**
     * @param  array<string, mixed>  $input  title, description, source, target, draft, reviewers (ids)
     */
    public function open(Repository $repository, User $by, array $input): PullRequest
    {
        $git = $repository->git();
        $branches = $repository->branches();
        $data = Validator::make($input, self::textRules() + [
            'source' => ['required', 'string', Rule::in($branches), 'different:target'],
            'target' => ['required', 'string', Rule::in($branches)],
            'draft' => ['boolean'],
            'reviewers' => ['array', 'max:20'],
            'reviewers.*' => ['integer'],
        ], ['source.different' => 'Choose two different branches.', 'source.in' => 'This branch does not exist.', 'target.in' => 'This branch does not exist.'])->validate();

        $head = (string) $git->branchCommit($data['source']);
        $base = $git->mergeBase((string) $git->branchCommit($data['target']), $head);

        if ($base === null) {
            throw ValidationException::withMessages(['source' => 'These two branches have no history in common.']);
        }

        if ($base === $head) {
            throw ValidationException::withMessages(['source' => $data['source'].' has nothing that is not in '.$data['target'].' already.']);
        }

        $open = $repository->pullRequests()->where('status', PullRequestStatus::Open);

        if ($same = (clone $open)->where('source', $data['source'])->where('target', $data['target'])->first()) {
            throw ValidationException::withMessages(['source' => 'There is a pull request for this already: #'.$same->number.'.']);
        }

        if ($open->count() >= self::LIMIT) {
            throw ValidationException::withMessages(['source' => 'There are '.self::LIMIT.' open pull requests here. Close some first.']);
        }

        $pull = PullRequest::start($repository, $by, ['head_sha' => $head, 'base_sha' => $base] + $data);
        $this->keep($pull, $git);
        $this->askReviewers($pull, $data['reviewers'] ?? [], $by, quietly: true);
        $pull->note('opened', $by, ['commits' => $git->countBetween($base, $head)]);

        return $pull;
    }

    /**
     * @param  array<string, mixed>  $input  title, description, target, draft
     */
    public function update(PullRequest $pull, User $by, array $input): void
    {
        $this->mine($pull, $by);
        $git = $pull->repository->git();
        $data = Validator::make($input, array_map(fn (array $rules) => ['sometimes', ...$rules], self::textRules() + [
            'target' => ['required', 'string', Rule::in($pull->repository->branches()), Rule::notIn([$pull->source])],
            'draft' => ['boolean'],
        ]), ['target.in' => 'This branch does not exist.', 'target.not_in' => 'Choose two different branches.'])->validate();

        if (! $pull->isOpen()) {
            unset($data['target'], $data['draft']);
        }

        $before = $pull->only('title', 'target', 'draft');
        $pull->fill($data);

        if ($pull->target !== $before['target']) {
            $pull->base_sha = $git->mergeBase((string) $git->branchCommit($pull->target), $pull->head_sha)
                ?? throw ValidationException::withMessages(['target' => 'These two branches have no history in common.']);
            $this->keep($pull, $git);
        }

        $pull->save();

        if ($pull->title !== $before['title']) {
            $pull->note('renamed', $by, ['from' => $before['title'], 'to' => $pull->title]);
        }

        if ($pull->target !== $before['target']) {
            $pull->note('retargeted', $by, ['from' => $before['target'], 'to' => $pull->target]);
        }

        if ($pull->draft !== $before['draft']) {
            $pull->note($pull->draft ? 'drafted' : 'ready', $by);
        }
    }

    /**
     * Ask members to look at it. The ones that are not in the list are no longer asked.
     *
     * @param  list<int>  $ids
     */
    public function askReviewers(PullRequest $pull, array $ids, User $by, bool $quietly = false): void
    {
        $this->writes($pull, $by);
        $members = $pull->repository->project->members()->whereIn('users.id', $ids)->where('users.id', '!=', $pull->user_id ?? 0)->get();
        $new = $members->reject(fn (User $member) => $pull->reviewers->contains($member));
        $pull->reviewers()->sync($members->modelKeys());
        $pull->unsetRelation('reviewers');

        if ($new->isNotEmpty() && ! $quietly) {
            $pull->note('asked', $by, ['people' => $new->pluck('name')->all(), 'ids' => $new->modelKeys()]);
        }
    }

    public function close(PullRequest $pull, User $by): void
    {
        $this->mine($pull, $by);
        $this->mustBeOpen($pull);
        $this->finish($pull, PullRequestStatus::Closed, $by);
        $pull->note('closed', $by);
    }

    public function reopen(PullRequest $pull, User $by): void
    {
        $this->mine($pull, $by);
        $git = $pull->repository->git();
        $head = $git->branchCommit($pull->source);

        if ($pull->status !== PullRequestStatus::Closed) {
            throw ValidationException::withMessages(['pull_request' => 'Only a closed pull request can be opened again.']);
        }

        if ($head === null || $git->branchCommit($pull->target) === null) {
            throw ValidationException::withMessages(['pull_request' => 'One of its two branches does not exist any more.']);
        }

        if ($pull->repository->pullRequests()->where('status', PullRequestStatus::Open)->where('source', $pull->source)->where('target', $pull->target)->exists()) {
            throw ValidationException::withMessages(['pull_request' => 'There is another one open for the same branches.']);
        }

        $pull->forceFill(['status' => PullRequestStatus::Open, 'finished_by' => null, 'finished_at' => null, 'head_sha' => $head])->save();
        $this->rebase($pull, $git);
        $pull->note('reopened', $by);
    }

    /**
     * @param  array<string, mixed>  $input  verdict, body, head_sha
     */
    public function review(PullRequest $pull, User $by, array $input): PullRequestReview
    {
        $this->mustBeOpen($pull);
        $data = Validator::make($input, [
            'verdict' => ['required', Rule::enum(ReviewVerdict::class)],
            'body' => ['nullable', 'string', 'max:20000', Rule::requiredIf(($input['verdict'] ?? null) === ReviewVerdict::Comment->value)],
            'head_sha' => ['nullable', 'string'],
        ], ['body.required' => 'Write something.'])->validate();

        if ($data['verdict'] !== ReviewVerdict::Comment->value) {
            $this->writes($pull, $by);

            if ($pull->user_id === $by->id) {
                throw ValidationException::withMessages(['verdict' => 'This pull request is yours: somebody else has to review it.']);
            }
        }

        $this->seen($pull, $data['head_sha'] ?? null, 'verdict');
        $review = $pull->reviews()->make(['verdict' => $data['verdict'], 'body' => $data['body'] ?? null, 'commit_sha' => $pull->head_sha]);
        $review->user_id = $by->id;
        $review->save();
        $pull->touch();
        rescue(fn () => PullRequestChanged::dispatch($pull, 'reviewed', $by, ['verdict' => $review->verdict->value, 'body' => $review->body]));

        return $review;
    }

    /**
     * @param  array<string, mixed>  $input  body, and thread_id or path, side and line
     */
    public function comment(PullRequest $pull, User $by, array $input): PullRequestComment
    {
        $data = Validator::make($input, [
            'body' => ['required', 'string', 'max:20000'],
            'thread_id' => ['nullable', 'integer', Rule::exists('pull_request_comments', 'id')->where('pull_request_id', $pull->id)->whereNull('thread_id')],
            'path' => ['nullable', 'string', 'max:1000', 'required_with:line'],
            'side' => ['nullable', 'in:old,new'],
            'line' => ['nullable', 'integer', 'min:1', 'required_with:path'],
            'head_sha' => ['nullable', 'string'],
        ], ['body.required' => 'Write something.', 'thread_id.exists' => 'This conversation does not exist any more.'])->validate();

        $comment = $pull->comments()->make(['body' => $data['body']]);
        $comment->user_id = $by->id;

        if (isset($data['thread_id'])) {
            $comment->thread_id = $data['thread_id'];
        } elseif (isset($data['path'])) {
            $this->seen($pull, $data['head_sha'] ?? null, 'body');
            $side = $data['side'] ?? 'new';
            $comment->fill([
                'path' => $data['path'], 'side' => $side, 'line' => $data['line'],
                'commit_sha' => $side === 'new' ? $pull->head_sha : $pull->base_sha,
                'excerpt' => $this->excerpt($pull, $data['path'], $side, $data['line']) ?? throw ValidationException::withMessages(['line' => 'This line is not in the changes.']),
            ]);
        }

        $comment->save();
        $pull->touch();
        rescue(fn () => PullRequestChanged::dispatch($pull, 'commented', $by, $comment->only('id', 'thread_id', 'path', 'line', 'body')));

        return $comment;
    }

    public function editComment(PullRequestComment $comment, User $by, mixed $body): void
    {
        abort_unless($comment->user_id === $by->id, 403);
        $data = Validator::make(['body' => $body], ['body' => ['required', 'string', 'max:20000']], ['body.required' => 'Write something.'])->validate();
        $comment->forceFill($data + ['edited_at' => now()])->save();
    }

    /** With its answers when it started a conversation: the page says so first. */
    public function deleteComment(PullRequestComment $comment, User $by): void
    {
        abort_unless($comment->user_id === $by->id || $this->role($comment->pullRequest, $by)?->canManage() === true, 403);
        $comment->delete();
    }

    public function resolve(PullRequestComment $comment, User $by, bool $resolved): void
    {
        abort_if($comment->thread_id !== null, 404);

        if ($comment->user_id !== $by->id && $comment->pullRequest->user_id !== $by->id) {
            $this->writes($comment->pullRequest, $by);
        }

        $comment->forceFill($resolved ? ['resolved_at' => now(), 'resolved_by' => $by->id] : ['resolved_at' => null, 'resolved_by' => null])->save();
    }

    /**
     * @param  array<string, mixed>  $input  method (merge or squash), head_sha, delete_branch
     */
    public function merge(PullRequest $pull, User $by, array $input): void
    {
        $this->mustBeOpen($pull);
        $data = Validator::make($input, [
            'method' => ['nullable', 'in:merge,squash'],
            'head_sha' => ['nullable', 'string'],
            'delete_branch' => ['boolean'],
        ])->validate();
        $this->seen($pull, $data['head_sha'] ?? null, 'merge');

        $ready = Readiness::of($pull);
        $refusal = $ready->refusal($this->role($pull, $by) ?? ProjectRole::Reporter) ?? ($ready->waiting[0] ?? null);

        if ($refusal !== null || $ready->tree === null || $ready->targetSha === null) {
            throw ValidationException::withMessages(['merge' => $refusal ?? 'It cannot be merged now.']);
        }

        $repository = $pull->repository;
        $git = $repository->git();
        $before = $git->refs();
        $squash = ($data['method'] ?? 'merge') === 'squash';
        $committer = ['name' => $by->name, 'email' => $by->email];
        $author = $squash && $pull->author !== null ? ['name' => $pull->author->name, 'email' => $pull->author->email] : $committer;
        $commit = $git->commitTree(
            $ready->tree,
            $squash ? [$ready->targetSha] : [$ready->targetSha, $pull->head_sha],
            $squash ? $pull->title.' (#'.$pull->number.')'.$this->coAuthors($pull, $git, $author) : 'Merge pull request #'.$pull->number.' from '.$pull->source."\n\n".$pull->title,
            $author,
            $committer,
        );

        if (! $git->moveRef('refs/heads/'.$pull->target, $commit, $ready->targetSha)) {
            throw ValidationException::withMessages(['merge' => $pull->target.' moved in this very moment. Try again.']);
        }

        // Before the push is recorded, which would find its commits in the target and close it by itself
        $pull->merge_sha = $commit;
        $pull->base_sha = $git->mergeBase($ready->targetSha, $pull->head_sha) ?? $pull->base_sha;
        $this->keep($pull, $git);
        $this->finish($pull, PullRequestStatus::Merged, $by);
        $pull->note('merged', $by, ['commit' => $commit, 'method' => $squash ? 'squash' : 'merge']);
        $this->audit->record(AuditAction::PullRequestMerged, $by, $repository, '#'.$pull->number.' '.$pull->title, ['source' => $pull->source, 'target' => $pull->target, 'commit' => $commit]);

        if ($data['delete_branch'] ?? false) {
            $this->removeBranch($pull, $by, $git);
        }

        app(PushRecorder::class)->record($repository, $by, $before);
    }

    /** The source branch, once nobody needs it. */
    public function deleteBranch(PullRequest $pull, User $by): void
    {
        $this->writes($pull, $by);
        abort_if($pull->isOpen(), 409);
        $git = $pull->repository->git();
        $before = $git->refs();

        if (! $this->removeBranch($pull, $by, $git)) {
            throw ValidationException::withMessages(['pull_request' => 'The branch has new commits, is protected, or is the default one: it stays.']);
        }

        app(PushRecorder::class)->record($pull->repository, $by, $before);
    }

    public function branchCanGo(PullRequest $pull, GitRepository $git): bool
    {
        return ! $pull->isOpen()
            && $git->branchCommit($pull->source) === $pull->head_sha
            && $pull->source !== $pull->repository->default_branch
            && $pull->repository->branchRules->every(fn ($rule) => $rule->delete || ! $rule->covers($pull->source))
            && ! $pull->repository->pullRequests()->where('status', PullRequestStatus::Open)->where(fn ($query) => $query->where('source', $pull->source)->orWhere('target', $pull->source))->exists();
    }

    /**
     * After any push: the open pull requests of the branches that moved follow
     * them, and the ones whose commits reached the target are over.
     *
     * @param  array<string, string>  $before
     * @param  array<string, string>  $after
     */
    public function pushed(Repository $repository, ?User $by, array $before, array $after): void
    {
        $open = $repository->pullRequests()->chaperone('repository')->where('status', PullRequestStatus::Open)->get();

        if ($open->isEmpty()) {
            return;
        }

        $git = $repository->git();

        foreach ($open as $pull) {
            [$source, $target] = [$after['refs/heads/'.$pull->source] ?? null, $after['refs/heads/'.$pull->target] ?? null];
            $moved = $source !== $pull->head_sha;

            if ($source === null || $target === null) {
                $this->finish($pull, PullRequestStatus::Closed, $by);
                $pull->note('branch_deleted', $by, ['branch' => $source === null ? $pull->source : $pull->target]);

                continue;
            }

            if (! $moved && $target === ($before['refs/heads/'.$pull->target] ?? null)) {
                continue;
            }

            if ($moved) {
                $was = $pull->head_sha;
                $pull->head_sha = $source;
            }

            if ($git->contains($target, $source)) {
                // Merged by hand, on somebody's computer, or emptied by a reset
                $done = ! $moved || $git->contains($source, $was);
                $this->keep($pull, $git);
                $this->finish($pull, $done ? PullRequestStatus::Merged : PullRequestStatus::Closed, $by);
                $pull->note($done ? 'merged' : 'emptied', $by, $done ? ['method' => 'push'] : []);

                continue;
            }

            $this->rebase($pull, $git);

            if ($moved) {
                $rewritten = ! $git->contains($source, $was);
                $pull->note($rewritten ? 'rewritten' : 'pushed', $by, ['commits' => $rewritten ? null : $git->countBetween($was, $source), 'from' => $was, 'to' => $source]);
            }
        }
    }

    /** What a person can say about the commits they saw is not for the ones that came after. */
    private function seen(PullRequest $pull, ?string $head, string $field): void
    {
        if ($head !== null && $head !== $pull->head_sha) {
            throw ValidationException::withMessages([$field => 'There are new commits. Look at them, then try again.']);
        }
    }

    private function rebase(PullRequest $pull, GitRepository $git): void
    {
        $pull->base_sha = $git->mergeBase((string) $git->branchCommit($pull->target), $pull->head_sha) ?? $pull->base_sha;
        $this->keep($pull, $git);
        $pull->save();
    }

    /** Hold on to its commits, also when the branches move on or go away. */
    private function keep(PullRequest $pull, GitRepository $git): void
    {
        $git->keepRef('pulls/'.$pull->number.'/head', $pull->head_sha);
        $git->keepRef('pulls/'.$pull->number.'/base', $pull->base_sha);
    }

    private function finish(PullRequest $pull, PullRequestStatus $status, ?User $by): void
    {
        $pull->forceFill(['status' => $status, 'finished_by' => $by?->id, 'finished_at' => now()])->save();
    }

    private function removeBranch(PullRequest $pull, User $by, GitRepository $git): bool
    {
        if (! $this->branchCanGo($pull, $git) || ! $git->deleteBranch($pull->source, $pull->head_sha)) {
            return false;
        }

        $pull->note('branch_removed', $by, ['branch' => $pull->source]);

        return true;
    }

    /** One commit out of many has one author: the others stay in the message, as Git hosts write them. */
    private function coAuthors(PullRequest $pull, GitRepository $git, array $author): string
    {
        $others = [];

        foreach ($git->commitsBetween($pull->base_sha, $pull->head_sha, 200) as $commit) {
            if (strcasecmp($commit['author_email'], $author['email']) !== 0) {
                $others[strtolower($commit['author_email'])] = 'Co-authored-by: '.$commit['author_name'].' <'.$commit['author_email'].'>';
            }
        }

        return $others === [] ? '' : "\n\n".implode("\n", $others);
    }

    /**
     * The commented line with the three before it, as [sign, old, new, text].
     *
     * @return list<array{0: string, 1: int|null, 2: int|null, 3: string}>|null
     */
    private function excerpt(PullRequest $pull, string $path, string $side, int $line): ?array
    {
        $file = Diff::between($pull->repository->git(), $pull->base_sha, $pull->head_sha, $path)['files'][0] ?? null;
        $column = $side === 'old' ? 1 : 2;

        foreach ($file['hunks'] ?? [] as $hunk) {
            foreach ($hunk['lines'] as $i => $row) {
                if ($row[$column] === $line) {
                    return array_slice($hunk['lines'], max(0, $i - 3), min(4, $i + 1));
                }
            }
        }

        return null;
    }

    private function role(PullRequest $pull, User $user): ?ProjectRole
    {
        return $pull->repository->project->roleOf($user);
    }

    private function writes(PullRequest $pull, User $by): void
    {
        abort_unless($this->role($pull, $by)?->canWrite() === true, 403);
    }

    /** Its author, or whoever looks after the repository. */
    private function mine(PullRequest $pull, User $by): void
    {
        $role = $this->role($pull, $by);
        abort_unless($role?->canManage() === true || ($role?->canWrite() === true && $pull->user_id === $by->id), 403);
    }

    private function mustBeOpen(PullRequest $pull): void
    {
        if (! $pull->isOpen()) {
            throw ValidationException::withMessages(['pull_request' => 'This pull request is '.$pull->status->value.' already.']);
        }
    }

    /**
     * @return array<string, list<mixed>>
     */
    private static function textRules(): array
    {
        return ['title' => ['required', 'string', 'max:200'], 'description' => ['nullable', 'string', 'max:50000']];
    }
}
