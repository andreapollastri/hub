<?php

namespace App\Jobs;

use App\Models\GitMirror;
use App\Services\Mirrors\GitMirrors;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Bring the copy of a repository on GitHub to where the one here is.
 *
 * Ten pushes in a minute are one job, and a push that arrives while it runs
 * is another.
 */
class SyncMirror implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 880;

    public int $uniqueFor = 900;

    /** @param  array<string, string>  $overwrite */
    public function __construct(public readonly int $mirrorId, public readonly array $overwrite = []) {}

    public function uniqueId(): string
    {
        return $this->mirrorId.($this->overwrite === [] ? '' : ':overwrite');
    }

    public function handle(GitMirrors $mirrors): void
    {
        $mirror = GitMirror::with('repository.project')->find($this->mirrorId);

        if ($mirror !== null) {
            $mirrors->sync($mirror, $this->overwrite);
        }
    }

    public function failed(?Throwable $e): void
    {
        GitMirror::whereKey($this->mirrorId)->update(['asked_at' => null, 'tried_at' => now(), 'retry_at' => now()->addHour(), 'error' => 'It did not end. The log of the server says why.']);
    }
}
