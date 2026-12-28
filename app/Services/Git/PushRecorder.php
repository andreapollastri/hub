<?php

namespace App\Services\Git;

use App\Models\Repository;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Deployments\Environments;
use App\Services\Mirrors\GitMirrors;
use App\Services\Packages\Composer\ComposerPackages;
use App\Services\Pipelines\PipelineTrigger;
use App\Services\Pipelines\Schedules;
use App\Services\PullRequests\PullRequests;
use App\Services\Security\SecurityScans;
use App\Services\Webhooks\WebhookSender;

/**
 * What Hub does when a push is over, whatever door it came through: the
 * default branch, the security log, the pull requests, the versions of a
 * Composer package, the pipelines, the copy on GitHub and the webhooks.
 */
final class PushRecorder
{
    public function __construct(
        private readonly ComposerPackages $packages,
        private readonly PipelineTrigger $pipelines,
        private readonly Schedules $schedules,
        private readonly WebhookSender $webhooks,
        private readonly AuditLog $audit,
    ) {}

    /**
     * @param  array<string, string>  $before  the refs before the push, from GitRepository::refs()
     */
    public function record(Repository $repository, User $user, array $before, string $trigger = 'push'): void
    {
        $git = $repository->git();
        $repository->forceFill(['pushed_at' => now(), 'default_branch' => $git->ensureHead() ?? $repository->default_branch])->save();
        // Hub may have moved one of its own branches while this came in
        $after = Environments::withoutOurs($repository, $git->refs());
        $before = Environments::withoutOurs($repository, $before);

        $this->audit->pushed($repository, $user, $before, $after);
        rescue(fn () => app(PushedSecrets::class)->record($repository, $user));

        rescue(fn () => app(PullRequests::class)->pushed($repository, $user, $before, $after));

        // The push is done and answered: a pipeline or a webhook that cannot start must not turn it into an error.
        rescue(fn () => $this->packages->pushed($repository));

        if (($before[$default = 'refs/heads/'.$repository->default_branch] ?? null) !== ($after[$default] ?? null)) {
            rescue(fn () => $this->schedules->read($repository));
            rescue(fn () => app(Environments::class)->read($repository));
        }

        rescue(fn () => app(SecurityScans::class)->pushed($repository, $before, $after));
        rescue(fn () => $this->pipelines->pushed($repository, $user, $before, $after, $trigger));
        rescue(fn () => app(GitMirrors::class)->pushed($repository));
        rescue(fn () => $this->webhooks->pushedAfterResponse($repository, $user, $before, $after));
    }
}
