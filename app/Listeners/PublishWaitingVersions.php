<?php

namespace App\Listeners;

use App\Enums\PipelineStatus;
use App\Events\PipelineFinished;
use App\Models\Package;
use App\Services\Packages\Composer\ComposerPackages;

/**
 * A pipeline passed: the versions of a private package that waited for it
 * come out.
 */
class PublishWaitingVersions
{
    public function __construct(private readonly ComposerPackages $packages) {}

    public function handle(PipelineFinished $event): void
    {
        if ($event->run->status !== PipelineStatus::Passed) {
            return;
        }

        Package::where('repository_id', $event->run->repository_id)->where('gated', true)
            ->whereHas('versions', fn ($query) => $query->where('held', true)->where('reference', $event->run->commit_sha))
            ->get()->each(fn (Package $package) => $this->packages->index($package));
    }
}
