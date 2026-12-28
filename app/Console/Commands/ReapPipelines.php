<?php

namespace App\Console\Commands;

use App\Enums\PipelineStatus;
use App\Models\PipelineRun;
use App\Services\Pipelines\PipelineRunner;
use Illuminate\Console\Command;

class ReapPipelines extends Command
{
    protected $signature = 'hub:pipelines-reap
        {--all : Every run that says it is running, not only the silent ones. For when the runner starts: nothing can be running then}';

    protected $description = 'Fail the pipeline runs whose runner went away, and remove what they left';

    public function handle(PipelineRunner $runner): int
    {
        if ($this->option('all')) {
            PipelineRun::where('status', PipelineStatus::Running->value)->update(['heartbeat_at' => null]);
        }

        $count = $runner->reap();

        $this->info($count === 0 ? 'No run was left behind.' : $count.' '.($count === 1 ? 'run was' : 'runs were').' left behind and marked as failed.');

        return self::SUCCESS;
    }
}
