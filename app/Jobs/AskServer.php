<?php

namespace App\Jobs;

use App\Enums\DeploymentStatus;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Server;
use App\Services\Deployments\Deployer;
use App\Services\Deployments\Environments;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * A server said that something changed: look at everything that is there.
 *
 * What it says is a reason to ask, and never the answer.
 */
class AskServer implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public int $uniqueFor = 60;

    public function __construct(public readonly int $serverId) {}

    public function uniqueId(): string
    {
        return (string) $this->serverId;
    }

    public function handle(Environments $environments, Deployer $deployer): void
    {
        $server = Server::find($this->serverId);

        foreach ($server === null ? [] : Environment::with('repository.project')->whereNull('gone_at')->where('settings->server', $server->name)->get() as $environment) {
            $running = Deployment::where('environment_id', $environment->id)->where('status', DeploymentStatus::Running)->get();
            $running->isEmpty() ? $environments->refresh($environment) : $running->each(fn (Deployment $deployment) => $deployer->soon($deployment));
        }
    }
}
