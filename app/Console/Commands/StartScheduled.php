<?php

namespace App\Console\Commands;

use App\Services\Pipelines\Schedules;
use Illuminate\Console\Command;

class StartScheduled extends Command
{
    protected $signature = 'hub:pipelines-schedule';

    protected $description = 'Start the pipelines whose time has come';

    public function handle(Schedules $schedules): int
    {
        foreach ($schedules->start() as $run) {
            $this->info($run->repository->fullName().': pipeline #'.$run->number);
        }

        return self::SUCCESS;
    }
}
