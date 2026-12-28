<?php

namespace App\Services\Mirrors;

use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * The repository on the other side, asked and written with Git.
 *
 * What opens it is in the environment and not among the arguments, which
 * everybody on a server can read in the list of the processes.
 */
final class Remote
{
    /**
     * @param  string  $path  the repository here
     * @param  array<string, string>  $config  settings of Git for this address alone
     */
    public function __construct(private readonly string $path, private readonly string $url, private readonly array $config = [], private readonly string $protocols = 'https') {}

    /**
     * Its branches and tags, each with the object it points to.
     *
     * @return array<string, string>
     */
    public function heads(): array
    {
        $process = $this->git(['ls-remote', '--heads', '--tags', '--refs', $this->url], 60);

        if (! $process->isSuccessful()) {
            throw $this->reason($process);
        }

        $heads = [];

        foreach (array_filter(explode("\n", trim($process->getOutput()))) as $line) {
            [$object, $ref] = explode("\t", $line, 2) + [1 => ''];
            if (preg_match('/^[0-9a-f]{40,64}$/', $object) === 1) {
                $heads[$ref] = $object;
            }
        }

        return $heads;
    }

    /**
     * Move some refs there, each only if it still is where we saw it: what
     * somebody pushed a moment ago is not lost.
     *
     * @param  array<string, array{0: string|null, 1: string|null}>  $moves  ref => what it becomes (null: it goes away), what it is now (null: it is not there)
     * @return array<string, string|null> ref => why it was refused, null for the ones that moved
     */
    public function push(array $moves, int $timeout): array
    {
        $leases = $specs = [];

        foreach ($moves as $ref => [$to, $now]) {
            $leases[] = '--force-with-lease='.$ref.':'.$now;
            $specs[] = $to.':'.$ref;
        }

        $process = $this->git(['push', '--porcelain', '--no-verify', ...$leases, $this->url, ...$specs], $timeout);
        $outcomes = [];

        foreach (explode("\n", $process->getOutput()) as $line) {
            $parts = explode("\t", $line);

            if (count($parts) === 3 && isset($moves[$ref = Str::after($parts[1], ':')])) {
                $outcomes[$ref] = $parts[0] === '!' ? trim(Str::betweenFirst($parts[2].')', '(', ')')) : null;
            }
        }

        // Not one line about the refs: it did not get that far
        if ($outcomes === [] && ! $process->isSuccessful()) {
            throw $this->reason($process);
        }

        return $outcomes + array_fill_keys(array_keys($moves), 'no answer');
    }

    /** @param  list<string>  $args */
    private function git(array $args, int $timeout): Process
    {
        $env = [
            'GIT_TERMINAL_PROMPT' => '0', 'LC_ALL' => 'C', 'GIT_ALLOW_PROTOCOL' => $this->protocols,
            // A trace asked for on the server would write the token in a log
            'GIT_TRACE' => false, 'GIT_TRACE_CURL' => false, 'GIT_CURL_VERBOSE' => false,
            'GIT_CONFIG_COUNT' => (string) count($this->config),
        ];

        foreach (array_keys($this->config) as $i => $key) {
            $env += ['GIT_CONFIG_KEY_'.$i => $key, 'GIT_CONFIG_VALUE_'.$i => $this->config[$key]];
        }

        $process = new Process([(string) config('hub.git_binary', 'git'), '--git-dir', $this->path, ...$args], null, $env, null, $timeout);

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            throw new MirrorException('It did not end in '.($timeout >= 120 ? intdiv($timeout, 60).' minutes' : $timeout.' seconds').'.');
        }

        return $process;
    }

    private function reason(Process $process): MirrorException
    {
        $said = $process->getErrorOutput();
        $host = (string) parse_url($this->url, PHP_URL_HOST);

        return new MirrorException(match (true) {
            (bool) preg_match('/Authentication failed|could not read Username|error: 40[13]|denied to|Permission to/i', $said) => $host.' does not accept the token: it is wrong, it has expired, or it cannot write to this repository.',
            // A private repository the token does not see is "not found" too
            (bool) preg_match('/not found|error: 404|does not appear to be a git repository/i', $said) => 'There is no such repository on '.$host.', or the token cannot see it.',
            (bool) preg_match('/redirect|error: 30[1278]/i', $said) => 'The repository has another address now. Write that one.',
            (bool) preg_match('/Could not resolve|Failed to connect|Connection (refused|timed out|reset)|timed out|Operation too slow|SSL|certificate/i', $said) => $host.' does not answer.',
            (bool) preg_match('/error: 5\d\d/', $said, $match) => $host.' has a problem of its own ('.Str::after($match[0], 'error: ').').',
            default => Str::limit(trim((string) preg_replace('/^(fatal|error|remote):\s*/m', '', $said)) ?: 'Git stopped without saying why.', 500),
        });
    }
}
