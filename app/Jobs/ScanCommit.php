<?php

namespace App\Jobs;

use App\Models\Repository;
use App\Services\Security\SecurityScans;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Look for problems of security in the files of a commit.
 */
class ScanCommit implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public readonly int $repositoryId, public readonly string $commit) {}

    public function handle(SecurityScans $scans): void
    {
        $repository = Repository::with('project')->find($this->repositoryId);

        if ($repository !== null) {
            $scans->run($repository, $this->commit);
        }
    }

    /** Nobody waits forever for a scan that broke: the page says so, and can ask for another. */
    public function failed(?Throwable $e): void
    {
        $repository = Repository::find($this->repositoryId);

        if ($repository !== null) {
            app(SecurityScans::class)->of($repository, $this->commit)?->update(['finished_at' => now(), 'error' => 'The scan did not end. The log of the server says why.']);
        }
    }
}
