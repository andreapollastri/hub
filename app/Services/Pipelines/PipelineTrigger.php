<?php

namespace App\Services\Pipelines;

use App\Enums\PipelineStatus;
use App\Events\PipelineStarted;
use App\Jobs\RunPipeline;
use App\Models\PipelineRun;
use App\Models\Repository;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Starts pipelines: after a push, after a commit from the web editor, by the
 * clock, or when someone asks for one.
 *
 * A commit gets a pipeline when it has a .hub.yml at its root. A file that
 * cannot be read still gets a run, already failed, that says what is wrong
 * with it: a pipeline that silently does not start is the worst kind.
 */
final class PipelineTrigger
{
    public const QUEUE = 'pipelines';

    /** Words in a commit message that keep a push from starting a pipeline. */
    private const SKIP = ['[skip ci]', '[ci skip]', '[skip hub]', '[hub skip]'];

    public static function enabled(): bool
    {
        return (bool) config('hub.pipelines.enabled');
    }

    /**
     * One run for every branch and tag a push created or moved.
     *
     * @param  array<string, string>  $before  the refs before the push, from GitRepository::refs()
     * @param  array<string, string>  $after  the refs after it
     * @return list<PipelineRun>
     */
    public function pushed(Repository $repository, ?User $user, array $before, array $after, string $trigger = 'push'): array
    {
        if (! self::enabled()) {
            return [];
        }

        $runs = [];
        $limit = (int) config('hub.pipelines.max_runs_per_push', 10);

        foreach ($after as $name => $commit) {
            if (($before[$name] ?? null) === $commit || count($runs) >= $limit) {
                continue;
            }

            [$type, $ref] = str_starts_with($name, 'refs/tags/')
                ? ['tag', substr($name, strlen('refs/tags/'))]
                : ['branch', substr($name, strlen('refs/heads/'))];

            if ($run = $this->start($repository, $user, $ref, $type, $commit, $trigger)) {
                $runs[] = $run;
            }
        }

        return $runs;
    }

    /**
     * The pipeline of a branch, because somebody asked for it.
     */
    public function byHand(Repository $repository, User $user, string $branch): PipelineRun
    {
        abort_unless(self::enabled(), 409, 'Pipelines are not enabled on this server.');

        $git = $repository->git();

        if (! in_array($branch, $repository->branches(), true)) {
            throw ValidationException::withMessages(['branch' => 'This branch does not exist.']);
        }

        return $this->start($repository, $user, $branch, 'branch', (string) $git->resolveCommit($branch), 'manual')
            ?? throw ValidationException::withMessages(['branch' => 'This branch has no '.config('hub.pipelines.file').' file.']);
    }

    /**
     * The same commit again, with the .hub.yml it has and the secrets of now.
     */
    public function again(PipelineRun $run, User $user): PipelineRun
    {
        abort_unless(self::enabled(), 409, 'Pipelines are not enabled on this server.');
        abort_if($run->repository->git()->resolveCommit($run->commit_sha) !== $run->commit_sha, 404);

        $again = $this->start($run->repository, $user, $run->ref, $run->ref_type, $run->commit_sha, 'rerun');
        abort_if($again === null, 404);

        return $again;
    }

    /**
     * Start a run on a commit. Null when the commit has no .hub.yml, when its
     * message asks to skip, or when pipelines are off.
     *
     * @param  'branch'|'tag'  $refType
     * @param  'push'|'editor'|'manual'|'rerun'|'schedule'  $trigger
     */
    public function start(Repository $repository, ?User $user, string $ref, string $refType, string $commit, string $trigger): ?PipelineRun
    {
        if (! self::enabled()) {
            return null;
        }

        $git = $repository->git();
        $file = $git->blob($commit, (string) config('hub.pipelines.file'), PipelineConfig::MAX_BYTES + 1);

        if ($file === null) {
            return null;
        }

        $last = $git->lastCommit($commit);
        $subject = (string) ($last['subject'] ?? '');

        if (in_array($trigger, ['push', 'editor'], true)) {
            foreach (self::SKIP as $word) {
                if (stripos($subject, $word) !== false) {
                    return null;
                }
            }
        }

        $attributes = [
            'trigger' => $trigger,
            'ref' => $ref,
            'ref_type' => $refType,
            'commit_sha' => $commit,
            'commit_subject' => mb_strimwidth($subject, 0, 250, '…'),
            'commit_author' => $last['author_name'] ?? null,
        ];

        try {
            $config = $file['content'] === null
                ? throw new PipelineConfigException([$file['binary'] ? 'The file is not text.' : 'The file is larger than '.(PipelineConfig::MAX_BYTES / 1024).' KB.'])
                : PipelineConfig::parse($file['content']);
        } catch (PipelineConfigException $e) {
            $run = PipelineRun::start($repository, $user, $attributes + ['status' => PipelineStatus::Failed, 'error' => $e->getMessage()]);
            $run->finish(PipelineStatus::Failed);

            return $run;
        }

        $run = DB::transaction(function () use ($repository, $user, $attributes, $config) {
            $run = PipelineRun::start($repository, $user, $attributes + ['status' => PipelineStatus::Queued, 'config' => $config->toArray()]);
            $position = 0;

            foreach ($config->stages as $stage => $steps) {
                foreach ($config->php as $php) {
                    $job = $run->jobs()->create(['position' => $position++, 'stage' => $stage, 'php' => $php, 'status' => PipelineStatus::Pending]);

                    $job->steps()->create(['position' => 0, 'name' => PipelineRunner::SETUP, 'command' => '', 'status' => PipelineStatus::Pending]);

                    foreach ($steps as $index => $step) {
                        $job->steps()->create(['position' => $index + 1, 'name' => $step['name'], 'command' => $step['command'], 'report' => $step['report'] ?? null, 'status' => PipelineStatus::Pending]);
                    }
                }
            }

            return $run;
        });

        rescue(fn () => PipelineStarted::dispatch($run));
        RunPipeline::dispatch($run->id)->onQueue(self::QUEUE);

        return $run;
    }
}
