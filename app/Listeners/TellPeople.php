<?php

namespace App\Listeners;

use App\Enums\DeploymentKind;
use App\Enums\DeploymentStatus;
use App\Enums\NoticeTopic;
use App\Enums\PipelineStatus;
use App\Enums\ProjectRole;
use App\Events\DeploymentChanged;
use App\Events\FindingsOpened;
use App\Events\MembershipChanged;
use App\Events\MirrorStopped;
use App\Events\PipelineFinished;
use App\Events\PullRequestChanged;
use App\Models\PipelineNote;
use App\Models\PipelineRun;
use App\Models\PipelineStep;
use App\Models\Project;
use App\Models\PullRequest;
use App\Models\SecurityFinding;
use App\Models\User;
use App\Services\Mirrors\GitMirrors;
use App\Services\Notices\Notices;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Who hears of what by email, and in which words.
 */
class TellPeople
{
    public function __construct(private readonly Notices $notices) {}

    public function handlePullRequest(PullRequestChanged $event): void
    {
        $pull = $event->pull;
        $who = $event->by->name ?? 'Somebody';
        $details = $event->details;

        if ($event->what === 'opened') {
            $asked = $pull->reviewers()->get();
            $this->tellOfPull($asked, NoticeTopic::Reviews, $event, $who.' opened it and asks for your review.', $pull->description);
            $this->tellOfPull($this->members($pull->repository->project)->whereNotIn('id', $asked->modelKeys()), NoticeTopic::NewPulls, $event, $who.' opened it.', $pull->description);

            return;
        }

        if ($event->what === 'asked') {
            $this->tellOfPull(User::whereKey($details['ids'] ?? [])->get(), NoticeTopic::Reviews, $event, $who.' asks for your review.', $pull->description);

            return;
        }

        $line = match ($event->what) {
            'reviewed' => $who.' '.(['approved' => 'approved it', 'changes' => 'asks for changes'][$details['verdict']] ?? 'reviewed it'),
            'commented' => $who.' commented',
            'pushed' => $who.' pushed '.($details['commits'] === 1 ? 'a commit' : $details['commits'].' commits'),
            'rewritten' => $who.' rewrote the commits',
            'merged' => $event->by === null ? 'It was merged' : $who.' merged it',
            'closed' => $who.' closed it',
            'branch_deleted' => 'It was closed, because the branch '.($details['branch'] ?? '').' was deleted',
            'emptied' => 'It was closed: its commits are in '.$pull->target.' already',
            'reopened' => $who.' opened it again',
            default => null,
        };

        if ($line === null) {
            return;
        }

        // New commits are news for who has read the ones before; the rest is for everybody in the conversation
        $people = in_array($event->what, ['pushed', 'rewritten'], true)
            ? User::whereIn('id', $pull->reviews()->select('user_id'))->get()
            : $this->inConversation($pull);

        $this->tellOfPull($people, NoticeTopic::Pulls, $event, $line.(isset($details['path']) ? ' on' : '.'), $details['body'] ?? null, isset($details['path']) ? $details['path'].':'.$details['line'] : null);
    }

    public function handlePipeline(PipelineFinished $event): void
    {
        $run = $event->run;

        if ($run->status === PipelineStatus::Canceled) {
            return;
        }

        $before = PipelineRun::where('repository_id', $run->repository_id)->where('ref', $run->ref)->where('ref_type', $run->ref_type)->where('id', '<', $run->id)
            ->whereIn('status', [PipelineStatus::Passed->value, PipelineStatus::Failed->value])->latest('id')->value('status');
        $failed = $run->status === PipelineStatus::Failed;

        // One that passes as always is not news
        if (! $failed && $before !== PipelineStatus::Failed) {
            return;
        }

        $repository = $run->repository;
        $project = $repository->project;
        $item = [
            'subject' => "[{$repository->fullName()}] ".($failed ? "Pipeline failed on {$run->ref}" : "Pipeline works again on {$run->ref}").": {$run->commit_subject}",
            'title' => 'Pipeline #'.$run->number.' '.($failed ? 'failed' : 'passed, after the last one failed'),
            'url' => url('/projects/'.$repository->fullName().'/pipelines/'.$run->number),
            'button' => 'Open the pipeline',
            'line' => $run->commit_subject.' · '.substr($run->commit_sha, 0, 7).' on '.$run->ref,
            'quote' => $failed ? $this->whatFailed($run) : null,
        ];

        $people = $run->user !== null ? collect([$run->user]) : $this->members($project)->filter(fn (User $member) => ProjectRole::from($member->pivot->role)->canManage());
        $this->notices->tell($people, NoticeTopic::Pipelines, $project, 'run:'.$run->id, $item);

        if ($run->ref_type === 'branch' && $run->ref === $repository->default_branch) {
            $told = $people->filter(fn (User $user) => $user->hearsOf(NoticeTopic::Pipelines, $project))->pluck('id');
            $this->notices->tell($this->members($project)->whereNotIn('id', $told), NoticeTopic::DefaultBranch, $project, 'run:'.$run->id, $item);
        }
    }

    public function handleDeployment(DeploymentChanged $event): void
    {
        $deployment = $event->deployment;
        $waits = $event->what === 'waiting';
        $bad = $event->what === 'finished' && in_array($deployment->status, [DeploymentStatus::Failed, DeploymentStatus::RolledBack, DeploymentStatus::Blocked, DeploymentStatus::Rejected], true);

        if (! $waits && ! $bad) {
            return;
        }

        $repository = $deployment->repository;
        $project = $repository->project;
        $where = $deployment->environment->name.($deployment->pullRequest === null ? '' : ' of #'.$deployment->pullRequest->number);
        $what = $deployment->kind === DeploymentKind::Rollback ? 'Rollback' : 'Deployment';
        $title = $waits ? $where.' waits for your approval' : $what.' to '.$where.' '.match ($deployment->status) {
            DeploymentStatus::RolledBack => 'rolled back',
            DeploymentStatus::Blocked => 'blocked',
            DeploymentStatus::Rejected => 'rejected',
            default => 'failed',
        };
        $people = $this->members($project)->filter(fn (User $member) => ProjectRole::from($member->pivot->role)->canManage());

        // What went wrong is also for who sent it. A preview is a matter of the people of its pull request
        if (! $waits) {
            $people = $deployment->pull_request_id === null && $deployment->status !== DeploymentStatus::Rejected ? $people->push($deployment->user) : collect([$deployment->user]);
        }

        $this->notices->tell($people, NoticeTopic::Deployments, $project, 'deployment:'.$deployment->id, [
            'subject' => '['.$repository->fullName().'] '.$title.': '.$deployment->commit_subject,
            'title' => $title,
            'url' => $deployment->url(),
            'button' => $waits ? 'Decide' : 'Open the deployment',
            'line' => $deployment->commit_subject.' · '.substr($deployment->commit_sha, 0, 7).($deployment->user === null ? '' : ', by '.$deployment->user->name),
            'quote' => $waits ? null : ($deployment->status === DeploymentStatus::Rejected ? $deployment->note : $deployment->error),
        ], $deployment->status === DeploymentStatus::Rejected ? $deployment->decidedBy : null);
    }

    public function handleFindings(FindingsOpened $event): void
    {
        $repository = $event->repository;
        $project = $repository->project;
        $count = count($event->findings);
        $title = $count === 1 ? $event->findings[0]->title : $count.' problems of security';

        $this->notices->tell($this->members($project)->filter(fn (User $member) => ProjectRole::from($member->pivot->role)->canManage()), NoticeTopic::Security, $project, 'security:'.$repository->id, [
            'subject' => '['.$repository->fullName().'] '.$title,
            'title' => $title.' in '.$repository->fullName(),
            'url' => url('/projects/'.$repository->fullName().'/security'),
            'button' => 'See what it is',
            'line' => $event->first ? 'Hub looked at this repository for the first time.' : 'New on '.$repository->default_branch.', high or critical:',
            'quote' => collect($event->findings)->take(10)->map(fn (SecurityFinding $finding) => '- '.$finding->title.' ('.(isset($finding->details['package'])
                ? $finding->details['package'].' '.$finding->details['version'].($finding->details['fixed'] === null ? '' : ', fixed in '.$finding->details['fixed'])
                : $finding->path.($finding->line === null ? '' : ':'.$finding->line)).')')->when($count > 10, fn (Collection $lines) => $lines->push('…'))->implode("\n"),
        ]);
    }

    public function handleMirror(MirrorStopped $event): void
    {
        $mirror = $event->mirror;
        $repository = $mirror->repository;
        $names = array_map(fn (array $stuck) => GitMirrors::short($stuck['ref']).($stuck['why'] === GitMirrors::DIVERGED ? ' has commits there that are not here' : ' was refused: '.$stuck['said']), $mirror->stuck ?? []);

        $this->notices->tell($this->members($repository->project)->filter(fn (User $member) => ProjectRole::from($member->pivot->role)->canManage()), NoticeTopic::Mirrors, $repository->project, 'mirror:'.$repository->id, [
            'subject' => '['.$repository->fullName().'] The copy on '.$mirror->place().' is behind',
            'title' => 'The copy of '.$repository->fullName().' is behind',
            'url' => $repository->htmlUrl().'/integrations',
            'button' => 'See what to do',
            'line' => $mirror->error !== null ? 'Hub could not write to '.$mirror->place().' for some time.' : 'Hub does not go on by itself on '.$mirror->place().':',
            'quote' => $mirror->error ?? collect($names)->take(10)->map(fn (string $name) => '- '.$name)->when(count($names) > 10, fn (Collection $lines) => $lines->push('…'))->implode("\n"),
        ]);
    }

    public function handleMembership(MembershipChanged $event): void
    {
        // Nobody did it: they accepted an invitation, or it was done on the server
        if ($event->by === null) {
            return;
        }

        $by = $event->by->name;
        $project = $event->project;

        $this->notices->tell([$event->person], NoticeTopic::Membership, $project, 'member:'.$project->id, [
            'subject' => '['.$project->name.'] '.($event->now === null ? 'You are no longer in this project' : 'You are '.$event->now->withArticle().' now'),
            'title' => $project->name,
            'url' => $event->now === null ? url('/projects') : url('/projects/'.$project->slug),
            'button' => $event->now === null ? 'Open Hub' : 'Open the project',
            'line' => match (true) {
                $event->now === null => $by.' removed you from the project.',
                $event->before === null => $by.' added you to the project as '.$event->now->withArticle().'.',
                default => $by.' made you '.$event->now->withArticle().'. You were '.$event->before->withArticle().'.',
            },
        ], $event->by);
    }

    /**
     * @param  iterable<User>  $people
     */
    private function tellOfPull(iterable $people, NoticeTopic $topic, PullRequestChanged $event, string $line, ?string $quote = null, ?string $where = null): void
    {
        $pull = $event->pull;

        $this->notices->tell($people, $topic, $pull->repository->project, 'pull:'.$pull->id, [
            'subject' => "[{$pull->repository->fullName()}] {$pull->title} (#{$pull->number})",
            'title' => $pull->title.' #'.$pull->number,
            'url' => $pull->url(),
            'button' => 'Open the pull request',
            'line' => $line,
            'where' => $where,
            'quote' => $quote === null ? null : Str::limit(trim($quote), 2000),
        ], $event->by, Notices::QUIET);
    }

    /**
     * Who opened it, who was asked, who reviewed and who commented.
     *
     * @return Collection<int, User>
     */
    private function inConversation(PullRequest $pull): Collection
    {
        return User::whereKey(collect([$pull->user_id])
            ->merge($pull->reviewers()->pluck('users.id'))
            ->merge($pull->reviews()->pluck('user_id'))
            ->merge($pull->comments()->pluck('user_id'))
            ->filter()->unique())->get();
    }

    /**
     * @return Collection<int, User>
     */
    private function members(Project $project): Collection
    {
        return $project->members()->get();
    }

    /** The first things to know about a run that failed, without opening it. */
    private function whatFailed(PipelineRun $run): string
    {
        if ($run->error !== null) {
            return Str::limit($run->error, 1000);
        }

        $step = PipelineStep::whereIn('pipeline_job_id', $run->jobs()->select('id'))->where('status', PipelineStatus::Failed->value)->orderBy('id')->first();
        $lines = $step === null ? [] : [$step->name.($step->tests ? ": {$step->tests['failed']} of {$step->tests['total']} tests failed" : ' failed')];

        foreach ($run->notes()->where('level', 'error')->limit(6)->get() as $i => $note) {
            /** @var PipelineNote $note */
            $lines[] = $i === 5 ? '…' : '- '.Str::limit(Str::squish(($note->title === null ? '' : $note->title.': ').$note->message), 200).($note->path === null ? '' : " ({$note->path}".($note->line === null ? '' : ':'.$note->line).')');
        }

        return implode("\n", $lines);
    }
}
