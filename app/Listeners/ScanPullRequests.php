<?php

namespace App\Listeners;

use App\Events\PullRequestChanged;
use App\Services\Security\SecurityScans;

/**
 * What a pull request brings is known before somebody reviews it.
 */
class ScanPullRequests
{
    public function __construct(private readonly SecurityScans $scans) {}

    public function handle(PullRequestChanged $event): void
    {
        if (in_array($event->what, ['opened', 'reopened', 'pushed', 'rewritten', 'retargeted'], true)) {
            $this->scans->forPull($event->pull);
        }
    }
}
