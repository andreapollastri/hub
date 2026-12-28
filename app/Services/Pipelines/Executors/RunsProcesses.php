<?php

namespace App\Services\Pipelines\Executors;

use Symfony\Component\Process\Process;

/**
 * Running a process while its output is read, with a way to stop it.
 */
trait RunsProcesses
{
    /**
     * @param  callable(string): void  $output
     * @param  callable(): bool  $stop
     * @param  callable(): void  $kill  ends the process when it must stop
     * @return array{exit: int|null, reason: 'done'|'stopped'|'timeout'}
     */
    private function watch(Process $process, callable $output, callable $stop, int $timeout, callable $kill): array
    {
        $process->setTimeout(null);
        $process->start();

        $deadline = microtime(true) + max(1, $timeout);
        $reason = 'done';

        while ($process->isRunning()) {
            $this->drain($process, $output);

            if ($stop()) {
                $reason = 'stopped';
            } elseif (microtime(true) > $deadline) {
                $reason = 'timeout';
            }

            if ($reason !== 'done') {
                $kill();
                $process->stop(5);

                break;
            }

            usleep(100_000);
        }

        $this->drain($process, $output);

        return ['exit' => $reason === 'done' ? $process->getExitCode() : null, 'reason' => $reason];
    }

    /**
     * @param  callable(string): void  $output
     */
    private function drain(Process $process, callable $output): void
    {
        $chunk = $process->getIncrementalOutput().$process->getIncrementalErrorOutput();

        if ($chunk !== '') {
            $output($chunk);
        }
    }

    /**
     * The environment of a process Hub starts for a pipeline: what the
     * system needs to find its programs, and nothing of Hub's own (its key,
     * its database, its mail password).
     *
     * @param  array<string, string>  $extra
     * @return array<string, string|false>
     */
    private function cleanEnvironment(array $extra = []): array
    {
        $keep = ['PATH', 'HOME', 'LANG', 'LC_ALL', 'TMPDIR', 'DOCKER_HOST', 'DOCKER_CONFIG', 'DOCKER_CONTEXT', 'XDG_RUNTIME_DIR',
            'http_proxy', 'https_proxy', 'no_proxy', 'HTTP_PROXY', 'HTTPS_PROXY', 'NO_PROXY', 'SSL_CERT_FILE', 'SSL_CERT_DIR'];
        $env = [];

        foreach (array_keys(getenv() + $_ENV + $_SERVER) as $name) {
            if (is_string($name) && ! in_array($name, $keep, true)) {
                $env[$name] = false;
            }
        }

        return $extra + $env;
    }
}
