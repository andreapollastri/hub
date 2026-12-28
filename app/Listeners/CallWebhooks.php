<?php

namespace App\Listeners;

use App\Events\DeploymentChanged;
use App\Events\PipelineFinished;
use App\Events\PipelineStarted;
use App\Events\PullRequestChanged;
use App\Services\Webhooks\WebhookSender;

/**
 * Pipelines, deployments and pull requests, for the webhooks that asked to hear of them.
 */
class CallWebhooks
{
    /** What the page of a pull request writes down, in the words of a webhook. The rest is not worth a call. */
    private const PULL_REQUESTS = [
        'opened' => 'opened', 'reopened' => 'reopened', 'pushed' => 'updated', 'rewritten' => 'updated', 'renamed' => 'edited', 'retargeted' => 'edited',
        'drafted' => 'drafted', 'ready' => 'ready', 'reviewed' => 'reviewed', 'commented' => 'commented',
        'closed' => 'closed', 'branch_deleted' => 'closed', 'emptied' => 'closed', 'merged' => 'merged',
    ];

    public function __construct(private readonly WebhookSender $webhooks) {}

    public function handleStarted(PipelineStarted $event): void
    {
        $this->webhooks->pipeline($event->run, 'started');
    }

    public function handleFinished(PipelineFinished $event): void
    {
        $this->webhooks->pipeline($event->run, 'finished');
    }

    public function handleDeployment(DeploymentChanged $event): void
    {
        $this->webhooks->deployment($event->deployment, $event->what);
    }

    public function handlePullRequest(PullRequestChanged $event): void
    {
        if (isset(self::PULL_REQUESTS[$event->what])) {
            $this->webhooks->pullRequest($event->pull, self::PULL_REQUESTS[$event->what], $event->by, $event->details);
        }
    }
}
