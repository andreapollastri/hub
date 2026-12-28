<?php

namespace App\Console\Commands;

use App\Models\GitMirror;
use App\Services\Mirrors\GitMirrors;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class Mirrors extends Command
{
    protected $signature = 'hub:mirrors {--all : Every one of them, not only the ones that have to try again}';

    protected $description = 'Bring the copies of the repositories on GitHub up to date';

    public function handle(GitMirrors $mirrors): int
    {
        GitMirror::when(! $this->option('all'), fn (Builder $query) => $query->where('retry_at', '<=', now()))->lazyById()
            ->each(function (GitMirror $mirror) use ($mirrors) {
                $mirror->forceFill(['retry_at' => null]);
                $mirrors->ask($mirror);
            });

        return self::SUCCESS;
    }
}
