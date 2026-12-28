<?php

namespace App\Jobs;

use App\Models\PipelineRun;
use App\Services\Pipelines\PipelineRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One pipeline run, taken from the "pipelines" queue by the runner:
 *
 *     php artisan queue:work --queue=pipelines --tries=1 --timeout=0
 */
class RunPipeline implements ShouldQueue
{
    use Queueable;

    /** A run is never started twice: what failed half-way is run again by a person. */
    public int $tries = 1;

    /** Its steps have their own time limit. */
    public int $timeout = 0;

    public function __construct(public readonly int $runId) {}

    public function handle(PipelineRunner $runner): void
    {
        // Runs a dead runner left behind, before this one starts.
        $runner->reap();

        $run = PipelineRun::find($this->runId);

        if ($run !== null) {
            $runner->run($run);
        }
    }
}
