<?php

namespace App\Services\Ssh;

/**
 * Runs Git on the streams of this very process, which are the ones of the
 * person's Git at the other end of the SSH connection.
 */
class GitProcess
{
    public function run(string $program, string $path, string $protocol): int
    {
        $process = proc_open(
            [(string) config('hub.git_binary', 'git'), $program, $path],
            [STDIN, STDOUT, STDERR],
            $pipes,
            null,
            array_filter(['PATH' => getenv('PATH'), 'HOME' => getenv('HOME'), 'GIT_PROTOCOL' => $protocol], fn ($value) => is_string($value) && $value !== ''),
        );

        return is_resource($process) ? proc_close($process) : 1;
    }
}
