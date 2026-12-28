<?php

namespace App\Jobs;

use App\Models\Deployment;
use App\Services\Deployments\Deployer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The next thing to do for a release. It asks the server and ends: a deploy
 * of ten minutes is a hundred short jobs, and the worker does others between.
 */
class AdvanceDeployment implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(public readonly int $deploymentId) {}

    public function handle(Deployer $deployer): void
    {
        $deployment = Deployment::with('repository.project', 'environment.repository.project')->find($this->deploymentId);

        if ($deployment !== null) {
            $deployer->advance($deployment);
        }
    }
}
