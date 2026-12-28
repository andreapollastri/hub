<?php

namespace App\Services\Pipelines\Executors;

use App\Models\PipelineRun;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The commands on this machine, as the user of the worker.
 *
 * Nothing stands between the code of the repository and the server, the PHP
 * is whatever this machine has, and there are no services. It exists to
 * develop and test Hub itself, and is refused in production.
 */
final class LocalExecutor implements Executor
{
    use RunsProcesses;

    public function open(JobContext $job, callable $log, callable $stop): void
    {
        if (app()->environment('production')) {
            throw new ExecutorException('The local executor runs the code of a repository on this server, unprotected. It is not for production: set HUB_PIPELINES_EXECUTOR=docker.');
        }

        if ($job->services !== []) {
            throw new ExecutorException('The local executor has no services ('.implode(', ', $job->services).'). They need the docker executor.');
        }

        $workspace = $this->path($job->workspace());

        if (is_dir($workspace)) {
            return;
        }

        File::ensureDirectoryExists($workspace, 0700);

        $process = Process::fromShellCommandline('"${:GIT}" --git-dir="${:REPOSITORY}" archive --format=tar "${:COMMIT}" | tar -x -f - -C "${:WORKSPACE}"', null, $this->cleanEnvironment());
        $process->setTimeout(600);
        $process->run(null, [
            'GIT' => (string) config('hub.git_binary', 'git'),
            'REPOSITORY' => $job->repositoryPath,
            'COMMIT' => $job->commit,
            'WORKSPACE' => $workspace,
        ]);

        if (! $process->isSuccessful()) {
            throw new ExecutorException('The files of the commit could not be copied to the workspace: '.mb_strimwidth(trim($process->getErrorOutput()), 0, 500, '…'));
        }

        $log('Local executor: PHP '.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.' of this machine, whatever the file asks for');
        $log('Workspace ready: the files of commit '.substr($job->commit, 0, 7).', without the Git history');
    }

    public function exec(JobContext $job, string $script, callable $output, callable $stop, int $timeout): array
    {
        // In a session of its own where the system can (Linux), so that stopping the step stops what it started too.
        $setsid = (new ExecutableFinder)->find('setsid');
        $process = new Process([...($setsid === null ? [] : [$setsid]), 'sh', '-s'], $this->path($job->workspace()), $this->cleanEnvironment());
        $process->setInput($script);

        return $this->watch($process, $output, $stop, $timeout, function () use ($process, $setsid): void {
            $pid = $process->getPid();

            if ($setsid !== null && $pid !== null && function_exists('posix_kill')) {
                posix_kill(-$pid, 9);
            } elseif ($process->isRunning()) {
                $process->signal(9);
            }
        });
    }

    public function workspace(JobContext $job): string
    {
        return $this->path($job->workspace());
    }

    public function reportsDirectory(JobContext $job): string
    {
        return $this->path($job->workspace()).'-reports';
    }

    public function reports(JobContext $job, int $maxBytes): array
    {
        $reports = [];

        foreach (File::glob($this->reportsDirectory($job).'/*.xml') as $file) {
            if (is_file($file) && ! is_link($file) && ($maxBytes -= filesize($file)) >= 0) {
                $reports[basename($file)] = (string) file_get_contents($file);
            }
        }

        File::deleteDirectory($this->reportsDirectory($job));

        return $reports;
    }

    public function collect(JobContext $job, array $paths, string $to, int $maxBytes): ?string
    {
        if (! is_dir($this->workspace($job))) {
            return null;
        }

        $process = new Process(['sh', '-s'], $this->workspace($job), $this->cleanEnvironment());
        $process->setInput($this->collectScript($paths));

        return $this->keep($process, $to, $maxBytes);
    }

    public function close(JobContext $job): void
    {
        //
    }

    public function prune(array $projects): void
    {
        //
    }

    public function finish(PipelineRun $run): void
    {
        foreach (File::glob($this->path('hub-ws-'.$run->id.'-*')) as $workspace) {
            File::deleteDirectory($workspace);
        }
    }

    private function path(string $name): string
    {
        return rtrim((string) config('hub.pipelines.path'), '/').'/workspaces/'.$name;
    }
}
