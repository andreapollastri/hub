<?php

namespace App\Events;

use App\Models\PipelineRun;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A run passed, failed or was canceled: nothing more happens to it.
 */
final class PipelineFinished
{
    use Dispatchable;

    public function __construct(public readonly PipelineRun $run) {}
}
