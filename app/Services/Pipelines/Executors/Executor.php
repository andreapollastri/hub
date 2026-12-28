<?php

namespace App\Services\Pipelines\Executors;

use App\Models\PipelineRun;

/**
 * Where the commands of a pipeline run.
 *
 * A job is opened, runs its steps one after the other and is closed. The
 * jobs of one run on one PHP version share a workspace: it holds the files
 * of the commit when the first of them opens, and whatever the earlier
 * stages left (vendor/, node_modules/, a build) when the later ones do.
 */
interface Executor
{
    /**
     * Get everything a job needs ready: its image, its services, its
     * workspace. What happens is told, line by line, to $log.
     *
     * @param  callable(string): void  $log
     *
     * @throws ExecutorException when the job cannot start
     */
    public function open(JobContext $job, callable $log): void;

    /**
     * Run a shell script in the job and return its exit code. Everything it
     * prints, errors included, goes to $output as it comes. $stop is asked
     * now and then: when it answers true the script is killed.
     *
     * @param  callable(string): void  $output
     * @param  callable(): bool  $stop
     * @return array{exit: int|null, reason: 'done'|'stopped'|'timeout'}
     */
    public function exec(JobContext $job, string $script, callable $output, callable $stop, int $timeout): array;

    /**
     * Remove what open() started. The workspace stays for the next stage.
     */
    public function close(JobContext $job): void;

    /**
     * Remove everything a run left behind, workspaces included.
     */
    public function finish(PipelineRun $run): void;
}
