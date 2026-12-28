<?php

namespace App\Console\Commands;

use App\Models\Repository;
use App\Services\Security\SecurityScans;
use Illuminate\Console\Command;

class ScanRepositories extends Command
{
    protected $signature = 'hub:security-scan {repository? : project/repository, or all of them}';

    protected $description = 'Look for secrets, risky code and vulnerable dependencies in the default branches. The worker runs it every night';

    public function handle(SecurityScans $scans): int
    {
        $only = $this->argument('repository');
        $asked = 0;

        Repository::with('project')->whereNotNull('pushed_at')->orderBy('id')->chunkById(100, function ($repositories) use ($scans, $only, &$asked) {
            foreach ($repositories as $repository) {
                if ($only === null || $repository->fullName() === $only) {
                    $asked += (int) rescue(fn () => $scans->again($repository), false);
                }
            }
        });

        if ($only !== null && $asked === 0) {
            $this->error('There is no such repository, or it is empty.');

            return self::FAILURE;
        }

        $this->line($asked.' '.str('repository')->plural($asked).' in the queue of the worker.');
        $scans->prune();

        return self::SUCCESS;
    }
}
