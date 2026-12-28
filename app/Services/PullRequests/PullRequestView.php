<?php

namespace App\Services\PullRequests;

use App\Enums\ProjectRole;
use App\Enums\ReviewVerdict;
use App\Models\PipelineNote;
use App\Models\PipelineRun;
use App\Models\PullRequest;
use App\Models\PullRequestComment;
use App\Models\PullRequestEvent;
use App\Models\PullRequestReview;
use App\Models\User;
use App\Services\Git\Diff;
use App\Services\Security\SecurityScans;
use App\Support\Markdown;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * A pull request as its page shows it to one person.
 */
final class PullRequestView
{
    public function __construct(private readonly PullRequest $pull, private readonly User $reader, private readonly ProjectRole $role) {}

    /**
     * A line of the list.
     *
     * @return array<string, mixed>
     */
    public static function summary(PullRequest $pull): array
    {
        return [
            'number' => $pull->number,
            'title' => $pull->title,
            'source' => $pull->source,
            'target' => $pull->target,
            'status' => $pull->status->value,
            'draft' => $pull->draft,
            'author' => $pull->author?->name,
            'created_at' => $pull->created_at->getTimestamp(),
            'updated_at' => $pull->updated_at->getTimestamp(),
            'finished_at' => $pull->finished_at?->getTimestamp(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function head(): array
    {
        $pull = $this->pull;
        $git = $pull->repository->git();
        $size = $this->remember('size:'.$pull->base_sha.':'.$pull->head_sha, function () use ($git, $pull) {
            $diff = Diff::between($git, $pull->base_sha, $pull->head_sha, '');

            return ['commits' => $git->countBetween($pull->base_sha, $pull->head_sha)] + array_intersect_key($diff, array_flip(['files_count', 'additions', 'deletions']));
        });

        return self::summary($pull) + $size + [
            'description' => $pull->description,
            'description_html' => Markdown::html($pull->description),
            'head_sha' => $pull->head_sha,
            'merge_sha' => $pull->merge_sha,
            'finished_by' => $pull->finishedBy?->name,
            'mine' => $pull->user_id === $this->reader->id,
            'comments_count' => $pull->comments()->count(),
        ];
    }

    /**
     * What it waits for, and what this person can do about it.
     *
     * @return array<string, mixed>
     */
    public function merge(PullRequests $pulls): array
    {
        $pull = $this->pull;

        if (! $pull->isOpen()) {
            return ['open' => false, 'can_delete_branch' => $this->role->canWrite() && $pulls->branchCanGo($pull, $pull->repository->git())];
        }

        $ready = Readiness::of($pull);

        return [
            'open' => true,
            'ready' => $ready->isReady(),
            'waiting' => $ready->waiting,
            'conflicts' => array_slice($ready->conflicts, 0, 20),
            'refusal' => $ready->refusal($this->role),
            'approvals' => $ready->approvals,
            'approvals_needed' => $ready->approvalsNeeded,
            'pipeline_needed' => $ready->pipelineNeeded,
            'security_needed' => $ready->securityNeeded,
            'findings' => $ready->findings === null ? null : array_map(SecurityScans::present(...), array_slice($ready->findings, 0, 50)),
        ];
    }

    /**
     * Who was asked, and who has said something.
     *
     * @return list<array<string, mixed>>
     */
    public function reviewers(): array
    {
        $said = $this->pull->reviews()->with('user:id,name')->whereNotNull('user_id')->where('verdict', '!=', ReviewVerdict::Comment->value)->get()->keyBy('user_id');

        return $this->pull->reviewers->concat($said->map(fn (PullRequestReview $review) => $review->user))->unique('id')->sortBy('name')
            ->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'asked' => $this->pull->reviewers->contains('id', $user->id),
                'verdict' => $said->get($user->id)?->verdict->value,
                // Given before the last push
                'stale' => $said->has($user->id) && $said->get($user->id)->commit_sha !== $this->pull->head_sha,
            ])->values()->all();
    }

    /**
     * What the pipeline of its last commit and the security scan said about the code.
     *
     * @return list<array<string, mixed>>
     */
    public function notes(): array
    {
        $said = $this->pull->pipeline()?->notes()->with('step:id,name')->get()->map(fn (PipelineNote $note) => $note->shown())->all() ?? [];
        $found = app(SecurityScans::class)->open($this->pull->repository, $this->pull->head_sha, $this->pull->base_sha) ?? [];

        return [...array_map(fn (array $finding, int $i) => [
            'id' => -1 - $i, 'kind' => PipelineNote::CHECK, 'level' => SecurityScans::stopping([$finding]) === [] ? 'warning' : 'error', 'step' => 'security', 'title' => null,
            'message' => $finding['title'].(isset($finding['details']['package']) ? ': '.$finding['details']['package'].' '.$finding['details']['version'] : ''), 'path' => $finding['path'], 'line' => $finding['line'],
        ], $found, array_keys($found)), ...$said];
    }

    /** @return array<string, mixed>|null */
    public static function pipeline(?PipelineRun $run): ?array
    {
        return $run === null ? null : ['number' => $run->number, 'status' => $run->status->value, 'duration' => $run->duration(), 'commit' => substr($run->commit_sha, 0, 7)];
    }

    /**
     * What happened and what was said, in the order it was.
     *
     * @return list<array<string, mixed>>
     */
    public function timeline(): array
    {
        $events = $this->pull->events()->with('user:id,name')->get()->map(fn (PullRequestEvent $event) => [
            'kind' => 'event', 'at' => $event->created_at->getTimestamp(), 'id' => 'e'.$event->id, 'by' => $event->user?->name, 'type' => $event->type, 'details' => $event->details ?? (object) [],
        ]);
        $reviews = $this->pull->reviews()->with('user:id,name')->get()->map(fn (PullRequestReview $review) => [
            'kind' => 'review', 'at' => $review->created_at->getTimestamp(), 'id' => 'r'.$review->id, 'by' => $review->user?->name, 'verdict' => $review->verdict->value,
            'body_html' => Markdown::html($review->body), 'commit' => substr($review->commit_sha, 0, 7), 'stale' => $review->commit_sha !== $this->pull->head_sha,
        ]);

        return $events->toBase()->concat($reviews)->concat(array_map(fn (array $thread) => ['kind' => 'thread', 'at' => $thread['at'], 'id' => 't'.$thread['id'], 'thread' => $thread], $this->threads()))
            ->sortBy('at', SORT_NUMERIC)->values()->all();
    }

    /**
     * The conversations, each on the line it is about now, if there still is one.
     *
     * @return list<array<string, mixed>>
     */
    public function threads(bool $onLines = false): array
    {
        $comments = $this->pull->comments()->with(['user:id,name', 'resolvedBy:id,name'])->get();
        $answers = $comments->whereNotNull('thread_id')->groupBy('thread_id');

        return $comments->whereNull('thread_id')->when($onLines, fn (Collection $list) => $list->whereNotNull('path'))->map(fn (PullRequestComment $first) => [
            'id' => $first->id,
            'at' => $first->created_at->getTimestamp(),
            'path' => $first->path,
            'side' => $first->side,
            'line' => $first->path === null ? null : $this->lineNow($first),
            'was' => $first->line,
            'excerpt' => $first->excerpt,
            'resolved' => $first->resolved_at !== null,
            'resolved_by' => $first->resolvedBy?->name,
            'can_resolve' => $this->role->canWrite() || $first->user_id === $this->reader->id || $this->pull->user_id === $this->reader->id,
            'comments' => collect([$first])->concat($answers->get($first->id, []))->map(fn (PullRequestComment $comment) => [
                'id' => $comment->id,
                'by' => $comment->user?->name,
                'at' => $comment->created_at->getTimestamp(),
                'edited' => $comment->edited_at !== null,
                'body' => $comment->body,
                'body_html' => Markdown::html($comment->body),
                'mine' => $comment->user_id === $this->reader->id,
                'can_delete' => $comment->user_id === $this->reader->id || $this->role->canManage(),
            ])->values()->all(),
        ])->values()->all();
    }

    private function lineNow(PullRequestComment $comment): ?int
    {
        $to = $comment->side === 'old' ? $this->pull->base_sha : $this->pull->head_sha;

        return $comment->commit_sha === $to ? $comment->line : $this->remember(
            'line:'.sha1(implode("\n", [$comment->commit_sha, $to, $comment->path, $comment->line])),
            fn () => ['line' => Diff::follow($this->pull->repository->git(), $comment->commit_sha, $to, $comment->path, $comment->line)],
        )['line'];
    }

    /**
     * Two commits never change, and neither does what is between them.
     *
     * @param  \Closure(): array<string, mixed>  $value
     * @return array<string, mixed>
     */
    private function remember(string $what, \Closure $value): array
    {
        return Cache::remember('hub:pull:'.$this->pull->repository->storage_key.':'.$what, now()->addDays(30), $value);
    }
}
