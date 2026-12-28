<?php

namespace App\Services\Pipelines\Executors;

use App\Models\PipelineRun;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Each job in a fresh container.
 *
 * A job gets a network of its own, the services it asked for on that
 * network, and one container from the image of its PHP version, where its
 * steps run one after the other. The files of the commit are in a Docker
 * volume, shared by the jobs of the run on the same PHP version; the caches
 * of Composer and npm are in another, kept from run to run for the project.
 *
 * Nothing of the server is mounted in a container: no directory, and never
 * the Docker socket. Containers run without Linux capabilities and cannot
 * gain privileges, with a limit on memory, processors and processes.
 */
final class DockerExecutor implements Executor
{
    use RunsProcesses;

    /** The image Hub builds itself, from runner/Dockerfile. */
    private const OWN_IMAGE = 'hub-runner:php%s';

    private const REPORTS = '/tmp/hub-reports';

    /** @var (callable(): bool)|null what open() was told to ask while it waits for Docker */
    private $stop = null;

    public function open(JobContext $job, callable $log, callable $stop): void
    {
        $this->stop = $stop;

        try {
            $this->start($job, $log);
        } finally {
            $this->stop = null;
        }
    }

    /** @param  callable(string): void  $log */
    private function start(JobContext $job, callable $log): void
    {
        $this->docker(['version', '--format', '{{.Server.Version}}'], 'Docker does not answer on this server. Pipelines need it: sudo hub-admin pipelines enable');

        $image = $this->image($job->php);
        $this->ensureImage($image, $job->php, $log);

        $network = $job->name('net');
        $this->docker(['network', 'create', '--label', 'hub.run='.$job->runId, $network], 'Could not create the network of the job.');

        foreach ($job->services as $service) {
            $this->startService($job, $service, $network, $log);
        }

        $fresh = ! $this->succeeds(['volume', 'inspect', $job->workspace()]);
        $this->docker(['volume', 'create', '--label', 'hub.run='.$job->runId, $job->workspace()], 'Could not create the workspace.');
        $this->docker(['volume', 'create', '--label', 'hub.cache=1', $this->cache($job)], 'Could not create the cache volume.');
        $this->giveVolumesToTheUserOfTheImage($job, $image);

        if ($fresh) {
            $this->checkOut($job, $image, $log);
        }

        $this->docker([
            'run', '--detach', '--init', '--name', $job->name(), '--label', 'hub.run='.$job->runId,
            '--network', $network,
            '--volume', $job->workspace().':/workspace', '--volume', $this->cache($job).':/cache',
            '--workdir', '/workspace',
            ...$this->limits(),
            $image, 'sleep', 'infinity',
        ], 'Could not start the container of the job.');

        $log('Container ready: '.$image.($job->services === [] ? '' : ', with '.implode(', ', $job->services)));
    }

    public function exec(JobContext $job, string $script, callable $output, callable $stop, int $timeout): array
    {
        $process = new Process([$this->binary(), 'exec', '--interactive', '--workdir', '/workspace', $job->name(), 'sh', '-s'], null, $this->cleanEnvironment());
        $process->setInput($script);

        // Killing the docker client would leave the command running in the container.
        return $this->watch($process, $output, $stop, $timeout, fn () => $this->quiet(['kill', $job->name()]));
    }

    public function workspace(JobContext $job): string
    {
        return '/workspace';
    }

    public function reportsDirectory(JobContext $job): string
    {
        return self::REPORTS;
    }

    public function reports(JobContext $job, int $maxBytes): array
    {
        // Each one after a line with its size and its name
        $process = new Process([$this->binary(), 'exec', '--interactive', $job->name(), 'sh', '-s'], null, $this->cleanEnvironment());
        $process->setInput('cd '.self::REPORTS.' 2>/dev/null || exit 0; for file in *.xml; do [ -f "$file" ] || continue; '
            .'size=$(wc -c <"$file"); [ "$size" -le '.$maxBytes.' ] || continue; echo "$size" "$file"; cat "$file"; echo; done; rm -rf '.self::REPORTS."\n");
        $process->setTimeout(120);
        $output = '';

        try {
            $process->disableOutput()->run(function (string $type, string $chunk) use (&$output, $maxBytes): void {
                if ($type === Process::OUT && strlen($output) < $maxBytes) {
                    $output .= $chunk;
                }
            });
        } catch (Throwable) {
            return [];
        }

        for ($at = 0, $reports = []; preg_match('/\G(\d+) ([^\n]{1,255})\n/', $output, $found, 0, $at) === 1;) {
            $at += strlen($found[0]);

            if (strlen($output) < $at + (int) $found[1]) {
                break;
            }

            $reports[$found[2]] = substr($output, $at, (int) $found[1]);
            $at += (int) $found[1] + 1;
        }

        return $reports;
    }

    public function collect(JobContext $job, array $paths, string $to, int $maxBytes): ?string
    {
        if (! $this->succeeds(['volume', 'inspect', $job->workspace()])) {
            return null;
        }

        $process = new Process([
            $this->binary(), 'run', '--rm', '--interactive', '--network', 'none', '--label', 'hub.run='.$job->runId,
            '--volume', $job->workspace().':/workspace:ro', '--workdir', '/workspace', ...$this->limits(),
            $this->image($job->php), 'sh', '-s',
        ], null, $this->cleanEnvironment());
        $process->setInput($this->collectScript($paths));

        return $this->keep($process, $to, $maxBytes);
    }

    public function prune(array $projects): void
    {
        foreach (array_filter(explode("\n", trim($this->quiet(['volume', 'ls', '--quiet', '--filter', 'label=hub.cache'])))) as $volume) {
            if (preg_match('/^hub-cache-(\d+)$/', $volume, $found) === 1 && ! in_array((int) $found[1], $projects, true)) {
                // One that is in use stays: it goes the next time
                $this->quiet(['volume', 'rm', $volume]);
            }
        }
    }

    public function close(JobContext $job): void
    {
        $this->quiet(['rm', '--force', '--volumes', $job->name(), ...array_map(fn (string $service) => $job->name($service), $job->services)]);
        $this->quiet(['network', 'rm', $job->name('net')]);
    }

    public function finish(PipelineRun $run): void
    {
        $label = 'label=hub.run='.$run->id;

        $this->removeAll(['ps', '--all', '--quiet', '--filter', $label], ['rm', '--force', '--volumes']);
        $this->removeAll(['network', 'ls', '--quiet', '--filter', $label], ['network', 'rm']);
        $this->removeAll(['volume', 'ls', '--quiet', '--filter', $label], ['volume', 'rm']);
    }

    /**
     * @param  list<string>  $list  the command that lists what a run left
     * @param  list<string>  $remove  the command that removes it
     */
    private function removeAll(array $list, array $remove): void
    {
        $ids = array_values(array_filter(explode("\n", trim($this->quiet($list)))));

        if ($ids !== []) {
            $this->quiet([...$remove, ...$ids]);
        }
    }

    public function image(string $php): string
    {
        return sprintf((string) config('hub.pipelines.image', self::OWN_IMAGE), $php);
    }

    /**
     * Build the image of a PHP version from runner/Dockerfile.
     *
     * @param  callable(string): void  $log
     */
    public function build(string $php, callable $log): void
    {
        $process = new Process([
            $this->binary(), 'build', '--build-arg', 'PHP_VERSION='.$php, '--tag', sprintf(self::OWN_IMAGE, $php), base_path('runner'),
        ], null, $this->cleanEnvironment(['BUILDKIT_PROGRESS' => 'plain']));

        $result = $this->watch($process, $log, $this->stop ?? fn () => false, 1800, fn () => null);

        if ($result['exit'] !== 0) {
            throw new ExecutorException('The image for PHP '.$php.' could not be built'.($result['reason'] === 'timeout' ? ' in 30 minutes.' : '. What Docker said is above.'));
        }
    }

    /**
     * @param  callable(string): void  $log
     */
    private function ensureImage(string $image, string $php, callable $log): void
    {
        if ($this->succeeds(['image', 'inspect', '--format', '{{.Id}}', $image])) {
            return;
        }

        if ($image === sprintf(self::OWN_IMAGE, $php)) {
            $log('The image for PHP '.$php.' is not on this server yet: building it. This takes a few minutes, once.');
            $this->build($php, $log);

            return;
        }

        $log('Pulling '.$image);
        $pull = new Process([$this->binary(), 'pull', '--quiet', $image], null, $this->cleanEnvironment());
        $result = $this->watch($pull, $log, $this->stop ?? fn () => false, 900, fn () => null);

        if ($result['exit'] !== 0) {
            throw new ExecutorException('The image '.$image.' could not be pulled.');
        }
    }

    /**
     * @param  callable(string): void  $log
     */
    private function startService(JobContext $job, string $service, string $network, callable $log): void
    {
        $definition = (array) config('hub.pipelines.services.'.$service);
        $name = $job->name($service);
        $args = ['run', '--detach', '--name', $name, '--label', 'hub.run='.$job->runId, '--network', $network, '--network-alias', $service, '--memory', '1g'];

        foreach ($definition['env'] ?? [] as $key => $value) {
            array_push($args, '--env', $key.'='.$value);
        }

        if (! empty($definition['tmpfs'])) {
            array_push($args, '--tmpfs', $definition['tmpfs']);
        }

        $log('Starting '.$service.' ('.$definition['image'].')');
        $this->docker([...$args, $definition['image']], 'The service '.$service.' could not be started.', 900);

        for ($waited = 0; $waited < 90; $waited += 2) {
            if ($this->succeeds(['exec', $name, ...$definition['ready']])) {
                return;
            }

            if (trim($this->quiet(['inspect', '--format', '{{.State.Running}}', $name])) !== 'true') {
                break;
            }

            sleep(2);
        }

        throw new ExecutorException('The service '.$service.' did not get ready. Its last words: '.mb_strimwidth(trim($this->quiet(['logs', '--tail', '5', $name])), 0, 500, '…'));
    }

    /**
     * An image whose jobs do not run as root (Hub's own runs them as
     * "runner") must find its two volumes writable. A new volume belongs to
     * root, and the cache may have been filled by another image: a container
     * that lives for a moment, as root, hands them over.
     */
    private function giveVolumesToTheUserOfTheImage(JobContext $job, string $image): void
    {
        $user = trim($this->quiet(['image', 'inspect', '--format', '{{.Config.User}}', $image]));

        if (in_array($user, ['', '0', 'root', '0:0', 'root:root'], true) || preg_match('/^[A-Za-z0-9_.-]+(:[A-Za-z0-9_.-]+)?$/', $user) !== 1) {
            return;
        }

        $this->docker([
            'run', '--rm', '--user', '0:0', '--network', 'none', '--label', 'hub.run='.$job->runId,
            '--volume', $job->workspace().':/workspace', '--volume', $this->cache($job).':/cache',
            $image, 'sh', '-c',
            'want=$(id -u "${1%%:*}" 2>/dev/null || echo "${1%%:*}"); for d in /workspace /cache; do [ "$(stat -c %u "$d")" = "$want" ] || chown -R "$1" "$d"; done',
            'sh', $user,
        ], 'The volumes of the job could not be prepared.', 600);
    }

    /**
     * The first job of a run on a PHP version puts the files of the commit in
     * the workspace. The files go through a pipe, from Git to a container:
     * nothing of the server is mounted.
     *
     * @param  callable(string): void  $log
     */
    private function checkOut(JobContext $job, string $image, callable $log): void
    {
        $process = Process::fromShellCommandline(
            '"${:GIT}" --git-dir="${:REPOSITORY}" archive --format=tar "${:COMMIT}" | "${:DOCKER}" run --rm --interactive --network none --volume "${:VOLUME}":/workspace --workdir /workspace "${:IMAGE}" tar -x -f -',
            null,
            $this->cleanEnvironment(),
        );
        $process->setEnv($this->cleanEnvironment([
            'GIT' => (string) config('hub.git_binary', 'git'),
            'REPOSITORY' => $job->repositoryPath,
            'COMMIT' => $job->commit,
            'DOCKER' => $this->binary(),
            'VOLUME' => $job->workspace(),
            'IMAGE' => $image,
        ]));

        if ($this->watch($process, fn () => null, $this->stop ?? fn () => false, 600, fn () => null)['exit'] !== 0) {
            throw new ExecutorException('The files of the commit could not be copied to the workspace: '.mb_strimwidth(trim($process->getErrorOutput()), 0, 500, '…'));
        }

        $log('Workspace ready: the files of commit '.substr($job->commit, 0, 7).', without the Git history');
    }

    /**
     * @return list<string>
     */
    private function limits(): array
    {
        return [
            '--memory', (string) config('hub.pipelines.memory', '2g'),
            '--cpus', (string) config('hub.pipelines.cpus', '2'),
            '--pids-limit', '2048',
            '--cap-drop', 'ALL',
            '--security-opt', 'no-new-privileges',
        ];
    }

    private function cache(JobContext $job): string
    {
        return 'hub-cache-'.$job->projectId;
    }

    private function binary(): string
    {
        return (string) config('hub.pipelines.docker_binary', 'docker');
    }

    /**
     * @param  list<string>  $args
     */
    private function docker(array $args, string $failure, int $timeout = 120): string
    {
        $process = new Process([$this->binary(), ...$args], null, $this->cleanEnvironment());

        if ($this->watch($process, fn () => null, $this->stop ?? fn () => false, $timeout, fn () => null)['exit'] !== 0) {
            $said = trim($process->getErrorOutput());

            throw new ExecutorException($failure.($said === '' ? '' : ' Docker said: '.mb_strimwidth($said, 0, 500, '…')));
        }

        return $process->getOutput();
    }

    /**
     * @param  list<string>  $args
     */
    private function succeeds(array $args): bool
    {
        $process = new Process([$this->binary(), ...$args], null, $this->cleanEnvironment());
        $process->setTimeout(60);

        try {
            return $process->run() === 0;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  list<string>  $args
     */
    private function quiet(array $args): string
    {
        $process = new Process([$this->binary(), ...$args], null, $this->cleanEnvironment());
        $process->setTimeout(120);

        try {
            $process->run();
        } catch (Throwable) {
            return '';
        }

        return $process->getOutput();
    }
}
