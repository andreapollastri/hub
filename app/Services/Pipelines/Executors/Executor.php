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
     * workspace. What happens is told, line by line, to $log. $stop is asked
     * now and then, as in exec().
     *
     * @param  callable(string): void  $log
     * @param  callable(): bool  $stop
     *
     * @throws ExecutorException when the job cannot start
     */
    public function open(JobContext $job, callable $log, callable $stop): void;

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
     * Where the files of the commit are for a step.
     */
    public function workspace(JobContext $job): string;

    /**
     * Where a step leaves its reports: a directory outside of the workspace.
     */
    public function reportsDirectory(JobContext $job): string;

    /**
     * The XML files in that directory, which is empty again afterwards.
     * After $maxBytes the rest is left out.
     *
     * @return array<string, string> name => contents
     */
    public function reports(JobContext $job, int $maxBytes): array;

    /**
     * Copy out of a workspace what matches some paths: the file itself when
     * it is one, an archive when they are more. It works also when the job
     * is closed.
     *
     * @param  list<string>  $paths  checked by PipelineConfig: they are read by a shell
     * @param  string  $to  the file to write on this server
     * @return string|null its name, or null when nothing matches
     *
     * @throws ExecutorException when it cannot be copied, or is larger than $maxBytes
     */
    public function collect(JobContext $job, array $paths, string $to, int $maxBytes): ?string;

    /**
     * Remove what open() started. The workspace stays for the next stage.
     */
    public function close(JobContext $job): void;

    /**
     * Remove everything a run left behind, workspaces included.
     */
    public function finish(PipelineRun $run): void;

    /**
     * Remove the caches of the projects that are not in this list any more.
     *
     * @param  list<int>  $projects
     */
    public function prune(array $projects): void;
}
