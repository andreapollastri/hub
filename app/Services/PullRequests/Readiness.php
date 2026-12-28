<?php

namespace App\Services\PullRequests;

use App\Enums\PipelineStatus;
use App\Enums\ProjectRole;
use App\Enums\ReviewVerdict;
use App\Models\BranchRule;
use App\Models\PipelineRun;
use App\Models\PullRequest;
use App\Models\PullRequestReview;
use App\Services\Git\BranchRules;
use App\Services\Git\GitException;
use App\Services\Security\SecurityScans;
use Illuminate\Support\Collection;

/**
 * Whether a pull request can be merged, and what it waits for: conflicts, the
 * approvals and the pipeline the rules of the target branch ask for.
 */
final class Readiness
{
    /**
     * @param  list<string>  $conflicts  files that both branches changed
     * @param  list<string>  $waiting  why it cannot be merged by anybody, in words
     * @param  Collection<int, BranchRule>  $rules
     * @param  Collection<int, PullRequestReview>  $reviews  the last word of each person, by their id
     */
    private function __construct(
        public readonly array $conflicts,
        public readonly array $waiting,
        public readonly int $approvals,
        public readonly int $approvalsNeeded,
        public readonly bool $pipelineNeeded,
        public readonly ?PipelineRun $pipeline,
        public readonly Collection $rules,
        public readonly Collection $reviews,
        /** What it brings that the target has not. Null while the scan is not over. */
        public readonly ?array $findings,
        public readonly bool $securityNeeded,
        public readonly ?string $tree,
        public readonly ?string $targetSha,
    ) {}

    public static function of(PullRequest $pull): self
    {
        $repository = $pull->repository;
        $git = $repository->git();
        $target = $git->branchCommit($pull->target);
        $rules = BranchRules::of($repository, $pull->target);
        $pipeline = $pull->pipeline();
        $reviews = self::lastWords($pull);
        $waiting = [];
        $conflicts = [];
        $tree = null;

        if ($target === null) {
            $waiting[] = 'The branch '.$pull->target.' does not exist any more.';
        } else {
            try {
                ['tree' => $tree, 'conflicts' => $conflicts] = $git->mergeTree($target, $pull->head_sha);
            } catch (GitException) {
                $waiting[] = 'The two branches cannot be put together: they have no history in common.';
            }
        }

        if ($pull->draft) {
            $waiting[] = 'It is a draft.';
        }

        if ($conflicts !== []) {
            $waiting[] = 'It has conflicts with '.$pull->target.'.';
        }

        $needed = (int) $rules->max('approvals');
        // An approval is about the commits it saw: after a push it has to be given again
        $approvals = $reviews->filter(fn (PullRequestReview $review) => $review->verdict === ReviewVerdict::Approved && $review->commit_sha === $pull->head_sha)->count();

        if ($needed > 0) {
            foreach ($reviews->where('verdict', ReviewVerdict::Changes) as $review) {
                $waiting[] = $review->user->name.' asked for changes.';
            }

            if ($approvals < $needed) {
                $waiting[] = $needed === 1 ? 'It needs an approval.' : 'It needs '.$needed.' approvals, and has '.$approvals.'.';
            }
        }

        $pipelineNeeded = $rules->contains('pipeline', true);

        if ($pipelineNeeded && $pipeline?->status !== PipelineStatus::Passed) {
            $waiting[] = match (true) {
                $pipeline === null => 'Its last commit has no pipeline, and '.$pull->target.' asks for one that passed.',
                $pipeline->isActive() => 'The pipeline is not over yet.',
                default => 'The pipeline of its last commit did not pass.',
            };
        }

        $scans = app(SecurityScans::class);
        // Asked already when it was opened, except for the ones that were there before the scans
        $scans->forPull($pull);
        $findings = $scans->open($repository, $pull->head_sha, $pull->base_sha);
        $securityNeeded = $rules->contains('security', true);

        if ($securityNeeded && ($findings === null || SecurityScans::stopping($findings) !== [])) {
            $waiting[] = $findings === null ? 'The security scan is not over yet.' : 'It brings a problem of security, high or worse.';
        }

        return new self($conflicts, $waiting, $approvals, $needed, $pipelineNeeded, $pipeline, $rules, $reviews, $findings, $securityNeeded, $tree, $target);
    }

    public function isReady(): bool
    {
        return $this->waiting === [];
    }

    /** Why this role cannot merge into the target, or null when it can. */
    public function refusal(ProjectRole $role): ?string
    {
        if (! $role->canWrite()) {
            return 'Your role reads: it does not merge.';
        }

        $rule = $this->rules->first(fn (BranchRule $rule) => ! $rule->letsMerge($role));

        return $rule === null ? null : ucfirst(BranchRule::mergers($rule->merge));
    }

    /**
     * What each member who can write said last, approval or request for
     * changes. Neither the author nor somebody who left counts.
     *
     * @return Collection<int, PullRequestReview>
     */
    private static function lastWords(PullRequest $pull): Collection
    {
        $project = $pull->repository->project;

        return $pull->reviews()->with('user')->whereNotNull('user_id')->where('verdict', '!=', ReviewVerdict::Comment->value)->get()
            ->reject(fn (PullRequestReview $review) => $review->user_id === $pull->user_id || $project->roleOf($review->user)?->canWrite() !== true)
            ->keyBy('user_id');
    }
}
