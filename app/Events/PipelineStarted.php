<?php

namespace App\Events;

use App\Models\PipelineRun;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A run is in the queue of the runner.
 */
final class PipelineStarted
{
    use Dispatchable;

    public function __construct(public readonly PipelineRun $run) {}
}
