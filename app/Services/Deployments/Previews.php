<?php

namespace App\Services\Deployments;

use App\Enums\DeploymentStatus;
use App\Jobs\RemovePreview;
use App\Models\Deployment;
use App\Models\Preview;
use App\Models\PullRequest;
use App\Models\Repository;

/**
 * The applications of the pull requests do not outlive them.
 */
final class Previews
{
    public function __construct(private readonly Deployer $deployer) {}

    /** A pull request is over: what waited is canceled, and its application goes. */
    public function close(PullRequest $pull): void
    {
        Deployment::where('pull_request_id', $pull->id)->whereIn('status', DeploymentStatus::notStarted())->get()
            ->each(fn (Deployment $deployment) => $this->deployer->finish($deployment, DeploymentStatus::Canceled, 'The pull request is closed.'));

        Preview::where('pull_request_id', $pull->id)->get()->each(fn (Preview $preview) => $this->remove($preview));
    }

    public function remove(Preview $preview): void
    {
        $preview->forceFill(['closing_at' => now(), 'error' => null])->save();
        RemovePreview::dispatch($preview->id)->afterCommit();
    }

    /** The repository goes, and takes its rows with it: the servers are told before. */
    public function forget(Repository $repository): void
    {
        Preview::whereIn('environment_id', $repository->environments()->select('id'))->whereNotNull('app')->whereNotNull('server_id')->get()
            ->each(fn (Preview $preview) => RemovePreview::dispatch(null, $preview->server_id, $preview->app));
    }

    /** The ones whose pull request closed while nobody was looking, and the ones a server refused to remove. */
    public function pickUp(): int
    {
        $left = Preview::whereHas('pullRequest', fn ($query) => $query->where('status', '!=', 'open'))
            ->where(fn ($query) => $query->whereNull('closing_at')->orWhere('closing_at', '<', now()->subHours(6)))->get();
        $left->each(fn (Preview $preview) => $this->remove($preview));

        return $left->count();
    }
}
