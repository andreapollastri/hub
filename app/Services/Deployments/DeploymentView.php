<?php

namespace App\Services\Deployments;

use App\Enums\DeploymentStatus;
use App\Enums\ProjectRole;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Preview;
use App\Models\PullRequest;

/**
 * Releases and environments as the pages and the API show them.
 */
final class DeploymentView
{
    public function __construct(private readonly Deployments $deployments) {}

    /**
     * What is needed for a list of releases, asked once.
     */
    public const WITH = ['environment:id,name,repository_id,paused_at', 'user:id,name', 'decidedBy:id,name', 'pullRequest:id,number,title', 'run:id,number'];

    /** Without the logs, which are long. */
    public const COLUMNS = ['id', 'repository_id', 'environment_id', 'pull_request_id', 'pipeline_run_id', 'number', 'kind', 'status', 'trigger', 'commit_sha', 'commit_subject', 'ref', 'user_id', 'decided_by', 'decided_at', 'note', 'app', 'url', 'release', 'error', 'started_at', 'finished_at', 'created_at'];

    /**
     * @return array<string, mixed>
     */
    public static function summary(Deployment $deployment): array
    {
        return [
            'number' => $deployment->number,
            'kind' => $deployment->kind->value,
            'status' => $deployment->status->value,
            'label' => $deployment->status->label(),
            'environment' => $deployment->environment->name,
            'pull' => $deployment->pullRequest?->only('number', 'title'),
            'commit' => ['sha' => $deployment->commit_sha, 'short' => substr($deployment->commit_sha, 0, 7), 'subject' => (string) $deployment->commit_subject],
            'ref' => $deployment->ref,
            'by' => $deployment->user?->name,
            'automatic' => $deployment->trigger === 'pipeline',
            'decided_by' => $deployment->decidedBy?->name,
            'decided_at' => $deployment->decided_at?->getTimestamp(),
            'note' => $deployment->note,
            'pipeline' => $deployment->run?->number,
            'release' => $deployment->release,
            'site' => $deployment->url,
            'error' => $deployment->error,
            'created_at' => $deployment->created_at?->getTimestamp(),
            'finished_at' => $deployment->finished_at?->getTimestamp(),
            'duration' => $deployment->duration(),
            'over' => $deployment->status->isOver(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function detail(Deployment $deployment): array
    {
        $settings = $deployment->settings;

        return self::summary($deployment) + [
            'steps' => collect($deployment->steps ?? [])->map(fn (array $step) => $step + ['log' => ($deployment->log ?? [])[$step['key']] ?? null])->all(),
            'server' => $settings['server'],
            'app' => $deployment->app,
            'cancelable' => in_array($deployment->status, DeploymentStatus::notStarted(), true),
            'paused' => $deployment->status === DeploymentStatus::Queued && $deployment->environment->paused_at !== null,
        ];
    }

    /**
     * An environment with what is live there, what is on its way, and what
     * this role can do about it.
     *
     * @return array<string, mixed>
     */
    public function environment(Environment $environment, ?ProjectRole $role): array
    {
        $settings = $environment->settings;
        $repository = $environment->repository;
        $git = $repository->git();
        $head = $git->branchCommit((string) $repository->default_branch);
        $live = $environment->live_commit;
        $releases = $environment->deployments()->with(self::WITH)->select(self::COLUMNS)->latest('id');
        // One that waits for somebody is not hidden by a rollback that came after it
        $latest = $environment->isForPulls() ? null : ((clone $releases)->whereIn('status', DeploymentStatus::open())->first() ?? $releases->first());
        $back = $environment->isForPulls() ? null : $this->deployments->previous($environment);

        return [
            'name' => $environment->name,
            'comes_from' => $environment->comesFrom(),
            'default_branch' => (string) $repository->default_branch,
            'server' => $settings['server'],
            'app' => $settings['app'],
            'domain' => $environment->app['domain'] ?? null,
            'php' => $environment->app['php'] ?? null,
            'error' => $environment->app_error,
            'missing' => $environment->app === null && $environment->app_error !== null && Environments::server($environment) !== null,
            'creating' => $environment->app_job !== null,
            'checked_at' => $environment->checked_at?->getTimestamp(),
            'pulls' => $environment->isForPulls(),
            'approval' => $environment->asksFirst(),
            'always_ask' => $environment->always_ask,
            'file_asks' => $settings['approval'],
            'health' => $settings['health'],
            'smoke' => $settings['smoke'],
            'rollback' => $settings['rollback'],
            'env' => array_keys($settings['env']),
            'paused' => $environment->paused_at === null ? null : ['at' => $environment->paused_at->getTimestamp(), 'by' => $environment->pausedBy?->name, 'why' => $environment->paused_why],
            'gone' => $environment->gone_at !== null,
            'live' => $environment->live_release === null ? null : [
                'release' => $environment->live_release,
                'at' => $environment->live_at?->getTimestamp(),
                'number' => $environment->live?->number,
                'by' => $environment->live?->user?->name,
                'commit' => $live === null ? null : ['sha' => $live, 'short' => substr($live, 0, 7), 'subject' => (string) ($git->lastCommit($live)['subject'] ?? '')],
                'behind' => $live === null || $head === null ? null : $git->countBetween($live, $head),
            ],
            'latest' => $latest === null ? null : self::summary($latest),
            'back_to' => $back === null || $role === null || ! self::mayGoBack($environment, $role) ? null : ['release' => $back->release, 'short' => substr($back->commit_sha, 0, 7), 'subject' => (string) $back->commit_subject],
            'previews' => $environment->isForPulls() ? $environment->previews()->with('pullRequest:id,number,title')->whereNotNull('app')->get()->map(fn (Preview $preview) => [
                'number' => $preview->pullRequest->number, 'title' => $preview->pullRequest->title, 'url' => $preview->url, 'app' => $preview->app,
                'short' => $preview->live_commit === null ? null : substr($preview->live_commit, 0, 7), 'at' => $preview->live_at?->getTimestamp(), 'closing' => $preview->closing_at !== null, 'error' => $preview->error,
            ])->all() : [],
        ];
    }

    /**
     * The application of a pull request, for its page. Null when the
     * repository makes none.
     *
     * @return array<string, mixed>|null
     */
    public static function preview(PullRequest $pull): ?array
    {
        $latest = Deployment::where('pull_request_id', $pull->id)->with(self::WITH)->select(self::COLUMNS)->latest('id')->first();
        $preview = Preview::where('pull_request_id', $pull->id)->whereNotNull('app')->first();

        if ($latest === null && $preview === null) {
            return null;
        }

        return [
            // The address before the first release answers nothing
            'url' => $preview?->live_commit === null || $preview->closing_at !== null ? null : $preview->url,
            'commit' => $preview?->live_commit === null ? null : substr($preview->live_commit, 0, 7),
            'current' => $preview?->live_commit === $pull->head_sha,
            'latest' => $latest === null ? null : self::summary($latest),
        ];
    }

    /** Where a release waits for a yes, going back is for the ones who can say it. */
    public static function mayGoBack(Environment $environment, ProjectRole $role): bool
    {
        return $environment->asksFirst() ? $role->canManage() : $role->canWrite();
    }
}
