<?php

namespace App\Console\Commands;

use App\Services\Pipelines\PipelineTrigger;
use App\Services\Server\Supervisor;
use Illuminate\Console\Command;

class Runner extends Command
{
    protected $signature = 'hub:runner {--runs= : How many at the same time, instead of HUB_PIPELINES_RUNS}';

    protected $description = 'Run the pipelines, as many at the same time as the settings say. The hub-runner service starts this';

    public function handle(Supervisor $supervisor): int
    {
        $this->call('hub:pipelines-prune');
        $runs = max(1, min(20, (int) ($this->option('runs') ?? config('hub.pipelines.runs'))));
        $this->info('Pipelines: '.$runs.' at a time.');

        // Each one leaves by itself every hour, between two runs, and comes back with fresh memory
        $supervisor->run(
            array_fill(0, $runs, ['queue:work', '--queue='.PipelineTrigger::QUEUE, '--tries=1', '--timeout=0', '--sleep=2', '--max-time=3600']),
            fn (string $text) => $this->line($text),
        );

        return self::SUCCESS;
    }
}
