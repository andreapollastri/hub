<?php

namespace App\Services\Pipelines;

use App\Models\PipelineRun;
use App\Models\PipelineSchedule;
use App\Models\Repository;

/**
 * The pipelines that run by the clock. The .hub.yml of the default branch
 * says when; Hub keeps the times aside, so that every minute it asks its
 * database and not every repository.
 */
final class Schedules
{
    public function __construct(private readonly PipelineTrigger $trigger) {}

    /**
     * Read them again: the default branch moved, or is another one.
     */
    public function read(Repository $repository): void
    {
        $wanted = $this->wanted($repository);
        $key = fn (array|PipelineSchedule $schedule) => $schedule['cron'].'|'.$schedule['timezone'].'|'.$schedule['branch'];
        $wanted = collect($wanted)->keyBy($key);
        $kept = PipelineSchedule::where('repository_id', $repository->id)->get()->keyBy($key);

        $kept->diffKeys($wanted)->each->delete();

        // The ones that were there already keep the time they had
        foreach ($wanted->diffKeys($kept) as $new) {
            $schedule = new PipelineSchedule($new);
            $schedule->repository_id = $repository->id;
            $schedule->next_at = $schedule->next();
            $schedule->save();
        }
    }

    /**
     * Start the ones whose time has come.
     *
     * @return list<PipelineRun>
     */
    public function start(): array
    {
        $runs = [];

        foreach (PipelineTrigger::enabled() ? PipelineSchedule::with('repository.project', 'lastRun')->where('next_at', '<=', now())->orderBy('next_at')->get() : [] as $schedule) {
            // Whoever moves the time starts the run: two workers do not start it twice
            if (PipelineSchedule::whereKey($schedule->id)->where('next_at', $schedule->getRawOriginal('next_at'))->update(['next_at' => $schedule->next()]) === 0) {
                continue;
            }

            // The one of last time is still going: there is no use in another behind it
            if ($schedule->lastRun?->isActive()) {
                continue;
            }

            $repository = $schedule->repository;
            $branch = $schedule->branch ?? (string) $repository->default_branch;
            $commit = rescue(fn () => $repository->git()->branchCommit($branch));
            $run = $commit === null ? null : rescue(fn () => $this->trigger->start($repository, null, $branch, 'branch', $commit, 'schedule'));

            if ($run !== null) {
                PipelineSchedule::whereKey($schedule->id)->update(['last_run_id' => $run->id]);
                $runs[] = $run;
            }
        }

        return $runs;
    }

    /**
     * @return list<array{cron: string, timezone: string, branch: string|null}>
     */
    private function wanted(Repository $repository): array
    {
        $git = $repository->git();
        $commit = $repository->default_branch === null ? null : $git->branchCommit($repository->default_branch);
        $file = $commit === null ? null : $git->blob($commit, (string) config('hub.pipelines.file'), PipelineConfig::MAX_BYTES + 1);

        try {
            return is_string($file['content'] ?? null) ? PipelineConfig::parse($file['content'])->schedule : [];
        } catch (PipelineConfigException) {
            // The run of the push says what is wrong with it. Until then nothing runs by the clock.
            return [];
        }
    }
}
