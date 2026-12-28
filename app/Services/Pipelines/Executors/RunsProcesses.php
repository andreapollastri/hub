<?php

namespace App\Services\Pipelines\Executors;

use Symfony\Component\Process\Process;
use Throwable;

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

            usleep(20_000);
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
     * What a shell answers with the paths of an artifact. The name of a file
     * alone goes to its errors, the contents to its output.
     *
     * @param  list<string>  $paths
     */
    private function collectScript(array $paths): string
    {
        return 'set --; for found in '.implode(' ', $paths).'; do [ -e "$found" ] && set -- "$@" "$found"; done'."\n"
            .'[ $# -gt 0 ] || exit 44'."\n"
            .'if [ $# -eq 1 ] && [ -f "$1" ]; then basename "$1" >&2; exec cat "$1"; fi'."\n"
            .'exec tar -cz "$@"'."\n";
    }

    /**
     * Keep the output of a process in a file of this server.
     */
    private function keep(Process $process, string $to, int $maxBytes): ?string
    {
        $file = fopen($to, 'wb') ?: throw new ExecutorException('The disk of the server does not take the file.');
        $size = 0;
        $said = '';
        $process->setTimeout(900);
        $process->disableOutput();

        try {
            $exit = $process->run(function (string $type, string $chunk) use ($file, &$size, &$said, $maxBytes): void {
                if ($type === Process::ERR) {
                    $said .= strlen($said) < 2000 ? $chunk : '';

                    return;
                }

                $size += strlen($chunk);

                if ($size > $maxBytes) {
                    throw new ExecutorException('It is larger than the '.round($maxBytes / 1048576).' MB one run can leave.');
                }

                if (fwrite($file, $chunk) !== strlen($chunk)) {
                    throw new ExecutorException('The disk of the server is full.');
                }
            });
        } catch (Throwable $e) {
            $process->stop(1);

            throw $e instanceof ExecutorException ? $e : new ExecutorException('It took too long to copy.');
        } finally {
            fclose($file);
        }

        if ($exit === 44) {
            return null;
        }

        if ($exit !== 0) {
            throw new ExecutorException('It could not be copied: '.mb_strimwidth(trim($said), 0, 300, '…'));
        }

        return trim($said);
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
