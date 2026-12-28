<?php

namespace App\Services\Pipelines;

use App\Enums\PipelineStatus;
use App\Models\PipelineJob;
use App\Models\PipelineRun;
use App\Models\PipelineStep;
use App\Models\Secret;
use App\Services\Pipelines\Executors\DockerExecutor;
use App\Services\Pipelines\Executors\Executor;
use App\Services\Pipelines\Executors\ExecutorException;
use App\Services\Pipelines\Executors\JobContext;
use App\Services\Pipelines\Executors\LocalExecutor;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs a pipeline: its stages in the order of the file, each stage once per
 * PHP version, each job one step after the other.
 *
 * A step that fails ends its job, and a stage with a failed job ends the
 * run: what comes after is skipped. The log of a step is saved while it
 * runs, so the page of the run can follow it.
 */
final class PipelineRunner
{
    /** The first step of every job: its image, its services, its workspace. */
    public const SETUP = 'Set up job';

    /** A run whose runner has been silent for this many seconds is taken for dead. */
    public const SILENCE = 300;

    private ?Executor $executor = null;

    private float $lastSave = 0.0;

    private float $lastCancelCheck = 0.0;

    private bool $canceled = false;

    public function __construct(?Executor $executor = null)
    {
        $this->executor = $executor;
    }

    public static function executor(): Executor
    {
        return match (config('hub.pipelines.executor')) {
            'local' => new LocalExecutor,
            default => new DockerExecutor,
        };
    }

    public function run(PipelineRun $run): void
    {
        // Only one worker gets a queued run.
        $claimed = PipelineRun::whereKey($run->id)->where('status', PipelineStatus::Queued->value)
            ->update(['status' => PipelineStatus::Running->value, 'started_at' => now(), 'heartbeat_at' => now()]);

        if ($claimed === 0) {
            return;
        }

        $run->refresh();
        $executor = $this->executor ??= self::executor();
        $outcome = PipelineStatus::Passed;

        try {
            $config = PipelineConfig::fromArray((array) $run->config);
            $secrets = $this->secrets($run, $config);
            $failedStage = false;

            foreach ($run->jobs()->get()->groupBy('stage') as $jobs) {
                foreach ($jobs as $job) {
                    if ($failedStage || $this->canceled) {
                        $this->skip($job, $this->canceled ? PipelineStatus::Canceled : PipelineStatus::Skipped);

                        continue;
                    }

                    $status = $this->runJob($run, $job, $config, $secrets, $executor);

                    if ($status === PipelineStatus::Canceled) {
                        $outcome = PipelineStatus::Canceled;
                    } elseif ($status === PipelineStatus::Failed && $outcome === PipelineStatus::Passed) {
                        $outcome = PipelineStatus::Failed;
                    }
                }

                // The other PHP versions of a stage still run; the next stage does not.
                $failedStage = $outcome !== PipelineStatus::Passed;
            }
        } catch (Throwable $e) {
            $outcome = PipelineStatus::Failed;
            $run->error = $e instanceof PipelineConfigException || $e instanceof ExecutorException
                ? $e->getMessage()
                : 'The runner stopped on an error of its own. It is in the log of the server.';

            if (! $e instanceof PipelineConfigException && ! $e instanceof ExecutorException) {
                Log::error('pipeline run failed', ['run' => $run->id, 'exception' => $e]);
            }

            $this->skipRest($run, PipelineStatus::Skipped);
        } finally {
            try {
                $executor->finish($run);
            } catch (Throwable $e) {
                Log::warning('pipeline cleanup failed', ['run' => $run->id, 'message' => $e->getMessage()]);
            }
        }

        $run->forceFill(['status' => $outcome, 'finished_at' => now(), 'heartbeat_at' => now()])->save();
    }

    /**
     * Runs whose runner went away (the server restarted, the worker was
     * killed) would stay "running" for ever: they are failed, and what they
     * left is removed.
     */
    public function reap(): int
    {
        $dead = PipelineRun::where('status', PipelineStatus::Running->value)
            ->where(fn ($query) => $query->whereNull('heartbeat_at')->orWhere('heartbeat_at', '<', now()->subSeconds(self::SILENCE)))
            ->get();

        foreach ($dead as $run) {
            $this->skipRest($run, PipelineStatus::Canceled);
            $run->forceFill([
                'status' => PipelineStatus::Failed,
                'error' => 'The runner stopped while this pipeline was running. Run it again.',
                'finished_at' => now(),
            ])->save();

            try {
                ($this->executor ??= self::executor())->finish($run);
            } catch (Throwable $e) {
                Log::warning('pipeline cleanup failed', ['run' => $run->id, 'message' => $e->getMessage()]);
            }
        }

        return $dead->count();
    }

    /**
     * @param  array<string, string>  $secrets
     */
    private function runJob(PipelineRun $run, PipelineJob $job, PipelineConfig $config, array $secrets, Executor $executor): PipelineStatus
    {
        $repository = $run->repository;
        $context = new JobContext($run->id, $job->id, $repository->project_id, $job->php, $repository->storagePath(), $run->commit_sha, $config->services);
        $env = $this->environment($run, $job, $config, $secrets);
        $status = PipelineStatus::Passed;

        $job->forceFill(['status' => PipelineStatus::Running, 'started_at' => now()])->save();

        try {
            foreach ($job->steps()->get() as $step) {
                if ($status !== PipelineStatus::Passed) {
                    $step->forceFill(['status' => $status === PipelineStatus::Canceled ? PipelineStatus::Canceled : PipelineStatus::Skipped])->save();

                    continue;
                }

                $status = $step->name === self::SETUP && $step->position === 0
                    ? $this->setUp($run, $step, $context, $executor, array_values($secrets))
                    : $this->runStep($run, $step, $context, $executor, $env, array_values($secrets));
            }
        } finally {
            try {
                $executor->close($context);
            } catch (Throwable $e) {
                Log::warning('pipeline job cleanup failed', ['job' => $job->id, 'message' => $e->getMessage()]);
            }
        }

        $job->forceFill(['status' => $status, 'finished_at' => now()])->save();

        return $status;
    }

    /**
     * @param  list<string>  $masked
     */
    private function setUp(PipelineRun $run, PipelineStep $step, JobContext $context, Executor $executor, array $masked): PipelineStatus
    {
        $log = new LogBuffer($masked, (int) config('hub.pipelines.max_log_bytes'));
        $step->forceFill(['status' => PipelineStatus::Running, 'started_at' => now()])->save();
        $status = PipelineStatus::Passed;

        try {
            $executor->open($context, function (string $line) use ($log, $step, $run): void {
                $log->write(str_ends_with($line, "\n") ? $line : $line."\n");
                $this->save($run, $step, $log);
            });
        } catch (ExecutorException $e) {
            $log->note($e->getMessage());
            $status = PipelineStatus::Failed;
        }

        if ($this->cancelRequested($run, true)) {
            $status = PipelineStatus::Canceled;
        }

        $this->save($run, $step, $log, true);
        $step->forceFill(['status' => $status, 'exit_code' => $status === PipelineStatus::Passed ? 0 : null, 'finished_at' => now()])->save();

        return $status;
    }

    /**
     * @param  array<string, string>  $env
     * @param  list<string>  $masked
     */
    private function runStep(PipelineRun $run, PipelineStep $step, JobContext $context, Executor $executor, array $env, array $masked): PipelineStatus
    {
        $log = new LogBuffer($masked, (int) config('hub.pipelines.max_log_bytes'));
        $timeout = (int) config('hub.pipelines.step_timeout');
        $step->forceFill(['status' => PipelineStatus::Running, 'started_at' => now()])->save();

        $result = $executor->exec(
            $context,
            StepScript::build($env, $step->command),
            function (string $chunk) use ($log, $step, $run): void {
                $log->write($chunk);
                $this->save($run, $step, $log);
            },
            fn (): bool => $this->cancelRequested($run),
            $timeout,
        );

        $log->flush();

        $status = match (true) {
            $result['reason'] === 'stopped' => PipelineStatus::Canceled,
            $result['reason'] === 'timeout' => PipelineStatus::Failed,
            $result['exit'] === 0 => PipelineStatus::Passed,
            default => PipelineStatus::Failed,
        };

        if ($result['reason'] === 'timeout') {
            $log->note('Stopped: the step ran for more than '.round($timeout / 60).' minutes.');
        } elseif ($result['reason'] === 'stopped') {
            $log->note('Canceled.');
        }

        $this->save($run, $step, $log, true);
        $step->forceFill(['status' => $status, 'exit_code' => $result['exit'], 'finished_at' => now()])->save();

        return $status;
    }

    /**
     * Save the log of a running step at most once a second, and tell the
     * world the runner is alive.
     */
    private function save(PipelineRun $run, PipelineStep $step, LogBuffer $log, bool $now = false): void
    {
        if (! $now && microtime(true) - $this->lastSave < 1.0) {
            return;
        }

        $this->lastSave = microtime(true);

        if ($log->changed() || $now) {
            PipelineStep::whereKey($step->id)->update(['log' => $log->text()]);
        }

        PipelineRun::whereKey($run->id)->update(['heartbeat_at' => now()]);
    }

    private function cancelRequested(PipelineRun $run, bool $now = false): bool
    {
        if ($this->canceled) {
            return true;
        }

        if (! $now && microtime(true) - $this->lastCancelCheck < 2.0) {
            return false;
        }

        $this->lastCancelCheck = microtime(true);
        PipelineRun::whereKey($run->id)->update(['heartbeat_at' => now()]);

        // A run that is not there any more went away with its repository
        return $this->canceled = PipelineRun::whereKey($run->id)->whereNull('cancel_requested_at')->doesntExist();
    }

    /**
     * The secrets the file asks for. One that the project does not have
     * stops the run before anything starts: a test that runs without its key
     * fails in ways that are hard to read.
     *
     * @return array<string, string>
     */
    private function secrets(PipelineRun $run, PipelineConfig $config): array
    {
        if ($config->secrets === []) {
            return [];
        }

        $values = Secret::where('project_id', $run->repository->project_id)->whereIn('name', $config->secrets)->get()
            ->mapWithKeys(fn (Secret $secret) => [$secret->name => (string) $secret->value])->all();

        $missing = array_diff($config->secrets, array_keys($values));

        if ($missing !== []) {
            throw new ExecutorException('This project has no secret named '.implode(', ', $missing).'. A maintainer adds it in the secrets of the project.');
        }

        return $values;
    }

    /**
     * What every step of a job finds in its environment.
     *
     * @param  array<string, string>  $secrets
     * @return array<string, string>
     */
    private function environment(PipelineRun $run, PipelineJob $job, PipelineConfig $config, array $secrets): array
    {
        $env = [
            'CI' => 'true',
            'HUB' => 'true',
            'HUB_RUN' => (string) $run->number,
            'HUB_COMMIT' => $run->commit_sha,
            'HUB_REF' => $run->ref,
            'HUB_REF_TYPE' => $run->ref_type,
            'HUB_STAGE' => $job->stage,
            'HUB_PHP' => $job->php,
            'HUB_REPOSITORY' => $run->repository->project->slug.'/'.$run->repository->slug,
            'COMPOSER_NO_INTERACTION' => '1',
            // There is no .git directory in the workspace for Composer to read the version from.
            'COMPOSER_ROOT_VERSION' => $run->ref_type === 'tag' ? ltrim($run->ref, 'vV') : 'dev-'.$run->ref,
        ];

        if (config('hub.pipelines.executor') !== 'local') {
            // The caches of the project outlive the run; the home of the job does not.
            $env += ['HOME' => '/tmp', 'COMPOSER_CACHE_DIR' => '/cache/composer', 'npm_config_cache' => '/cache/npm'];
        }

        foreach ($config->services as $service) {
            $env = (array) config('hub.pipelines.services.'.$service.'.job_env', []) + $env;
        }

        // The file may set its own variables, and a secret wins over a variable of the same name.
        return $secrets + $config->env + $env;
    }

    private function skip(PipelineJob $job, PipelineStatus $status): void
    {
        $job->steps()->update(['status' => $status->value]);
        $job->forceFill(['status' => $status])->save();
    }

    /**
     * Whatever of a run did not finish gets a final state.
     */
    private function skipRest(PipelineRun $run, PipelineStatus $status): void
    {
        $unfinished = [PipelineStatus::Pending->value, PipelineStatus::Running->value];

        foreach ($run->jobs()->whereIn('status', $unfinished)->get() as $job) {
            $job->steps()->whereIn('status', $unfinished)->update(['status' => $status->value]);
            $job->forceFill(['status' => $status])->save();
        }
    }
}
