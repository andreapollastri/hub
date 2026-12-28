<?php

namespace App\Services\Deployments;

use App\Enums\AuditAction;
use App\Enums\DeploymentKind;
use App\Enums\DeploymentStatus;
use App\Enums\PipelineStatus;
use App\Enums\ProjectRole;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\PipelineRun;
use App\Models\PullRequest;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Which commit goes where, and who said so.
 *
 * A pipeline that passed starts a release by itself; a person starts one by
 * hand, says yes or no to the ones that wait, and goes back. What happens on
 * the server is for the Deployer.
 */
final class Deployments
{
    /** Pipelines nobody pushed for: one that passes at night is not a reason to release at night. */
    private const NOT_FROM = ['schedule'];

    public function __construct(private readonly Deployer $deployer, private readonly AuditLog $audit) {}

    /**
     * A pipeline passed: its commit goes to the environments that take its
     * branch, and to the preview of its pull request.
     *
     * @return list<Deployment>
     */
    public function pipelinePassed(PipelineRun $run): array
    {
        if ($run->status !== PipelineStatus::Passed || in_array($run->trigger, self::NOT_FROM, true)) {
            return [];
        }

        $started = [];

        foreach ($run->repository->environments()->whereNull('gone_at')->get() as $environment) {
            /** @var Environment $environment */
            $environment->setRelation('repository', $run->repository);

            if ($environment->isForPulls()) {
                $pulls = $run->ref_type !== 'branch' ? [] : $run->repository->pullRequests()->where('status', 'open')->where('source', $run->ref)->where('head_sha', $run->commit_sha)->get();

                foreach ($pulls as $pull) {
                    if (! $this->isThere($environment, $run->commit_sha, $pull)) {
                        $started[] = $this->begin($environment, $run->commit_sha, 'pipeline', $run->user, $run, $pull);
                    }
                }
            } elseif ($environment->takes($run->ref_type, $run->ref) && ! $this->isThere($environment, $run->commit_sha)) {
                $started[] = $this->begin($environment, $run->commit_sha, 'pipeline', $run->user, $run);
            }
        }

        return $started;
    }

    /** Whether a commit is there already, or on its way, or older than the one that is. */
    private function isThere(Environment $environment, string $commit, ?PullRequest $pull = null): bool
    {
        $last = $environment->deployments()->where('pull_request_id', $pull?->id)->where('kind', DeploymentKind::Deploy)
            ->whereIn('status', [...DeploymentStatus::open(), DeploymentStatus::Succeeded])->latest('id')->first();
        $live = $pull === null ? $environment->live_commit : $environment->previews()->firstWhere('pull_request_id', $pull->id)?->live_commit;

        if ($commit === $live && $last?->status->isOver() !== false) {
            return true;
        }

        // Two pushes in a row, and the pipeline of the first one ends after the other
        return $last !== null && ($last->commit_sha === $commit ? ! $last->status->isOver() : $environment->repository->git()->contains($last->commit_sha, $commit));
    }

    /**
     * Somebody asks for a commit to go to an environment.
     *
     * @param  array<string, mixed>  $input  ref: a branch, a tag or a commit
     */
    public function byHand(Environment $environment, array $input, User $by, ProjectRole $role): Deployment
    {
        $data = Validator::make($input, ['ref' => ['required', 'string', 'max:250']])->validate();
        $this->mustBeOpen($environment);

        if ($environment->isForPulls()) {
            throw ValidationException::withMessages(['ref' => 'This environment is for the pull requests: each of them goes there by itself.']);
        }

        $commit = $environment->repository->git()->resolveCommit($data['ref']);

        if ($commit === null) {
            throw ValidationException::withMessages(['ref' => 'There is no branch, tag or commit called '.$data['ref'].'.']);
        }

        // One that was there once was looked at already: going back to it is always allowed
        if (! $this->wasThere($environment, $commit) && ! $this->mayGo($environment, $commit)) {
            throw ValidationException::withMessages(['ref' => 'This commit is not in what goes to '.$environment->name.': '.$environment->comesFrom().'.']);
        }

        $same = $environment->deployments()->whereIn('status', DeploymentStatus::open())->where('commit_sha', $commit)->where('kind', DeploymentKind::Deploy)->first();

        if ($same !== null) {
            throw ValidationException::withMessages(['ref' => 'This commit is on its way already: #'.$same->number.'.']);
        }

        $run = PipelineRun::where('repository_id', $environment->repository_id)->where('commit_sha', $commit)->latest('id')->first();
        // Whoever can approve approves by asking
        $deployment = $this->begin($environment, $commit, 'manual', $by, $run, approvedBy: $role->canManage() ? $by : null, ref: $data['ref']);
        $this->audit->record(AuditAction::DeploymentAsked, $by, $environment->repository, $environment->name, ['commit' => substr($commit, 0, 7), 'number' => $deployment->number]);

        return $deployment;
    }

    private function wasThere(Environment $environment, string $commit): bool
    {
        return $environment->deployments()->where('commit_sha', $commit)->where('status', DeploymentStatus::Succeeded)->exists();
    }

    /** Whether a commit is in one of the branches or tags that go there. By hand only: in the default branch, or a tag. */
    private function mayGo(Environment $environment, string $commit): bool
    {
        $git = $environment->repository->git();
        $byHand = ($environment->settings['branches'] ?? null) === [] && $environment->settings['tags'] === [];

        foreach ($git->refs() as $name => $head) {
            [$type, $ref] = str_starts_with($name, 'refs/tags/') ? ['tag', substr($name, 10)] : ['branch', substr($name, 11)];
            $takes = $byHand ? $type === 'tag' || $ref === $environment->repository->default_branch : $environment->takes($type, $ref);

            if ($takes && ($head === $commit || ($type === 'branch' && $git->contains($head, $commit)))) {
                return true;
            }
        }

        return false;
    }

    private function begin(Environment $environment, string $commit, string $trigger, ?User $user, ?PipelineRun $run, ?PullRequest $pull = null, ?User $approvedBy = null, ?string $ref = null): Deployment
    {
        $deployment = Deployment::start($environment, [
            'kind' => DeploymentKind::Deploy, 'status' => DeploymentStatus::Checking, 'trigger' => $trigger,
            'commit_sha' => $commit, 'commit_subject' => mb_strimwidth((string) ($environment->repository->git()->lastCommit($commit)['subject'] ?? ''), 0, 250, '…'),
            'ref' => $ref ?? $run?->ref, 'pipeline_run_id' => $run?->id, 'pull_request_id' => $pull?->id, 'user_id' => $user?->id, 'app' => $environment->settings['app'],
        ]);

        if ($approvedBy !== null) {
            $deployment->forceFill(['decided_by' => $approvedBy->id, 'decided_at' => now()])->save();
        }

        $this->others($deployment)->whereIn('status', DeploymentStatus::notStarted())->get()->each(function (Deployment $older) use ($deployment) {
            $older->forceFill(['status' => DeploymentStatus::Superseded, 'error' => 'Replaced by #'.$deployment->number.'.', 'finished_at' => now()])->save();
        });
        $this->deployer->soon($deployment);

        return $deployment;
    }

    /**
     * The other releases for the same application.
     *
     * @return Builder<Deployment>
     */
    private function others(Deployment $deployment): Builder
    {
        return Deployment::where('environment_id', $deployment->environment_id)->where('pull_request_id', $deployment->pull_request_id)->where('id', '!=', $deployment->id);
    }

    public function approve(Deployment $deployment, User $by): void
    {
        $this->take($deployment, [DeploymentStatus::Waiting], DeploymentStatus::Queued);
        $deployment->forceFill(['decided_by' => $by->id, 'decided_at' => now()]);
        $deployment->step('approval', 'Approval', 'done');
        $deployment->save();
        $this->audit->record(AuditAction::DeploymentApproved, $by, $deployment->repository, $deployment->environment->name, ['commit' => substr($deployment->commit_sha, 0, 7), 'number' => $deployment->number]);
        $this->deployer->soon($deployment);
    }

    /** @param  array<string, mixed>  $input  note */
    public function reject(Deployment $deployment, array $input, User $by): void
    {
        $data = Validator::make($input, ['note' => ['nullable', 'string', 'max:500']])->validate();
        $this->take($deployment, [DeploymentStatus::Waiting], DeploymentStatus::Rejected);
        $deployment->forceFill(['decided_by' => $by->id, 'decided_at' => now(), 'note' => $data['note'] ?? null]);
        $deployment->step('approval', 'Approval', 'failed');
        $this->audit->record(AuditAction::DeploymentRejected, $by, $deployment->repository, $deployment->environment->name, array_filter(['commit' => substr($deployment->commit_sha, 0, 7), 'number' => $deployment->number, 'note' => $data['note'] ?? null]));
        $this->deployer->finish($deployment, DeploymentStatus::Rejected);
    }

    /** Before it goes to the server: from then on Cipi does not stop in the middle. */
    public function cancel(Deployment $deployment, User $by): void
    {
        $this->take($deployment, DeploymentStatus::notStarted(), DeploymentStatus::Canceled);

        // Who approved it stays written
        if ($deployment->decided_by === null) {
            $deployment->forceFill(['decided_by' => $by->id, 'decided_at' => now()]);
        }

        $this->deployer->finish($deployment, DeploymentStatus::Canceled);
    }

    /** Back to the release that was there before the one of now. */
    public function rollback(Environment $environment, User $by): Deployment
    {
        $this->mustBeOpen($environment);
        $to = $this->previous($environment);

        if ($to === null) {
            throw ValidationException::withMessages(['environment' => 'There is no release before this one that Hub knows of.']);
        }

        if ($environment->deployments()->whereNull('pull_request_id')->where('status', DeploymentStatus::Running)->exists()) {
            throw ValidationException::withMessages(['environment' => 'A release is going there now. Wait for it to end.']);
        }

        $deployment = Deployment::start($environment, [
            'kind' => DeploymentKind::Rollback, 'status' => DeploymentStatus::Queued, 'trigger' => 'manual',
            'commit_sha' => $to->commit_sha, 'commit_subject' => $to->commit_subject, 'ref' => $to->ref, 'pipeline_run_id' => $to->pipeline_run_id, 'user_id' => $by->id, 'app' => $environment->settings['app'],
        ]);
        $this->audit->record(AuditAction::RolledBack, $by, $environment->repository, $environment->name, ['to' => substr($to->commit_sha, 0, 7), 'number' => $deployment->number]);
        $this->deployer->soon($deployment);

        return $deployment;
    }

    /**
     * What a rollback goes back to: the release that Cipi has next to the one
     * of now. Null when what is live is not something Hub put there.
     */
    public function previous(Environment $environment): ?Deployment
    {
        $live = $environment->live;

        if ($live === null || $live->kind === DeploymentKind::Rollback) {
            return null;
        }

        return $environment->deployments()->whereNull('pull_request_id')->where('status', DeploymentStatus::Succeeded)->where('id', '<', $live->id)
            ->where('release', $live->from_release)->latest('id')->first();
    }

    /**
     * Change the state of a release, unless it changed by itself in the
     * meantime: two people press at the same time, and the worker goes on.
     *
     * @param  list<DeploymentStatus>  $from
     */
    private function take(Deployment $deployment, array $from, DeploymentStatus $to): void
    {
        if (Deployment::whereKey($deployment->id)->whereIn('status', $from)->update(['status' => $to]) === 0) {
            $status = Deployment::whereKey($deployment->id)->value('status');

            throw ValidationException::withMessages(['deployment' => match (true) {
                $status === null || $status->isOver() => 'It is over already.',
                $status === DeploymentStatus::Running => 'It is on the server: it cannot be stopped in the middle. Roll back when it ends.',
                default => 'It does not wait for an approval.',
            }]);
        }

        $deployment->refresh();
    }

    private function mustBeOpen(Environment $environment): void
    {
        if ($environment->gone_at !== null) {
            throw ValidationException::withMessages(['ref' => 'The environment '.$environment->name.' is not in .hub.yml any more.']);
        }
    }
}
