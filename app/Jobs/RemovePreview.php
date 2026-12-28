<?php

namespace App\Jobs;

use App\Enums\DeploymentStatus;
use App\Models\Deployment;
use App\Models\Preview;
use App\Models\Server;
use App\Services\Deployments\Cipi;
use App\Services\Deployments\CipiException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Take the application of a pull request off its server.
 *
 * With a server and an application instead of the preview when its repository
 * was deleted: then nothing here remembers it.
 */
class RemovePreview implements ShouldQueue
{
    use Queueable;

    public int $tries = 40;

    public int $timeout = 90;

    public function __construct(public readonly ?int $previewId, public readonly ?int $serverId = null, public readonly ?string $app = null) {}

    public function handle(): void
    {
        $preview = $this->previewId === null ? null : Preview::with('pullRequest', 'environment.repository', 'server')->find($this->previewId);

        if ($preview === null && $this->app === null) {
            return;
        }

        // Opened again before its turn came
        if ($preview?->pullRequest->isOpen()) {
            $preview->forceFill(['closing_at' => null])->save();

            return;
        }

        // Cipi would remove it under a deploy that is running
        if ($preview !== null && Deployment::where('pull_request_id', $preview->pull_request_id)->where('status', DeploymentStatus::Running)->exists()) {
            $this->release(20);

            return;
        }

        $server = $preview === null ? Server::find($this->serverId) : $preview->server;
        $app = $preview === null ? $this->app : $preview->app;

        try {
            if ($server !== null && $app !== null) {
                (new Cipi($server))->deletePreview($app);
            }
        } catch (CipiException $e) {
            if ($e->isPassing() && $this->attempts() < $this->tries) {
                $this->release(120);

                return;
            }

            $preview?->forceFill(['error' => $e->getMessage()])->save();

            return;
        }

        if ($preview !== null) {
            $git = $preview->environment->repository->git();
            $branch = $preview->environment->branch($preview->pullRequest);
            $head = $git->branchCommit($branch);

            if ($head !== null) {
                $git->deleteBranch($branch, $head);
            }

            $preview->delete();
        }
    }
}
