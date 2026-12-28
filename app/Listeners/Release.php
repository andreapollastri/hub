<?php

namespace App\Listeners;

use App\Enums\PipelineStatus;
use App\Events\PipelineFinished;
use App\Events\PullRequestChanged;
use App\Services\Deployments\Deployments;
use App\Services\Deployments\Previews;

/**
 * A pipeline that passes sends its commit on its way, and a pull request that
 * ends takes its application with it.
 */
class Release
{
    public function __construct(private readonly Deployments $deployments, private readonly Previews $previews) {}

    public function handlePipeline(PipelineFinished $event): void
    {
        if ($event->run->status === PipelineStatus::Passed) {
            $this->deployments->pipelinePassed($event->run);
        }
    }

    public function handlePullRequest(PullRequestChanged $event): void
    {
        if (in_array($event->what, ['closed', 'merged', 'branch_deleted', 'emptied'], true)) {
            $this->previews->close($event->pull);
        } elseif (in_array($event->what, ['opened', 'reopened'], true) && ($run = $event->pull->pipeline()) !== null) {
            // The pipeline of its last commit may have passed before anybody opened it
            $this->deployments->pipelinePassed($run);
        }
    }
}
