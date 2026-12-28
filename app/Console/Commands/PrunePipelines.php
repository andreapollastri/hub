<?php

namespace App\Console\Commands;

use App\Models\PipelineArtifact;
use App\Models\Project;
use App\Services\Pipelines\PipelineRunner;
use Illuminate\Console\Command;

class PrunePipelines extends Command
{
    protected $signature = 'hub:pipelines-prune {--artifacts : Only the artifacts: the caches need the right to talk to Docker}';

    protected $description = 'Remove the artifacts whose days are over, and the caches of projects that are gone';

    public function handle(): int
    {
        $this->info(PipelineArtifact::prune().' expired artifacts removed.');

        if (! $this->option('artifacts')) {
            rescue(fn () => PipelineRunner::executor()->prune(Project::pluck('id')->all()));
        }

        return self::SUCCESS;
    }
}
