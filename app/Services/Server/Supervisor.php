<?php

namespace App\Services\Server;

use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Keeps some commands of Hub running next to each other, for a service of
 * systemd: one that ends is started again, and all of them stop with it.
 */
final class Supervisor
{
    private bool $stopping = false;

    /**
     * @param  list<list<string>>  $commands  each one an Artisan command with its arguments
     * @param  callable(string): void  $output
     */
    public function run(array $commands, callable $output): void
    {
        foreach (function_exists('pcntl_signal') ? [SIGTERM, SIGINT] : [] as $signal) {
            pcntl_async_signals(true);
            pcntl_signal($signal, function (): void {
                $this->stopping = true;
            });
        }

        $php = (new PhpExecutableFinder)->find(false) ?: PHP_BINARY;
        $processes = [];
        $started = [];

        while (! $this->stopping) {
            foreach ($commands as $i => $command) {
                if (($processes[$i] ?? null)?->isRunning()) {
                    continue;
                }

                // One that ends as soon as it starts does not get to keep a processor busy
                if (time() - ($started[$i] ?? 0) < 3) {
                    continue;
                }

                $started[$i] = time();
                $processes[$i] = new Process([$php, base_path('artisan'), ...$command], base_path(), timeout: null);
                $processes[$i]->start();
            }

            foreach ($processes as $process) {
                $text = $process->getIncrementalOutput().$process->getIncrementalErrorOutput();
                $process->clearOutput()->clearErrorOutput();

                if (trim($text) !== '') {
                    $output(rtrim($text));
                }
            }

            usleep(500_000);
        }

        // A worker that is asked to stop finishes what it is doing. Systemd decides how long that may take.
        foreach ($processes as $process) {
            if ($process->isRunning()) {
                $process->signal(15);
            }
        }

        foreach ($processes as $process) {
            $process->wait();
        }
    }
}
