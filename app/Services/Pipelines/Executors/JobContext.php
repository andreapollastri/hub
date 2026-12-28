<?php

namespace App\Services\Pipelines\Executors;

/**
 * What an executor needs to know about one job.
 */
final class JobContext
{
    /**
     * @param  list<string>  $services
     */
    public function __construct(
        public readonly int $runId,
        public readonly int $jobId,
        public readonly int $projectId,
        public readonly string $php,
        public readonly string $repositoryPath,
        public readonly string $commit,
        public readonly array $services,
    ) {}

    /**
     * A name for the things of this job (a container, a network), unique on the server.
     */
    public function name(string $suffix = ''): string
    {
        return 'hub-'.$this->runId.'-'.$this->jobId.($suffix === '' ? '' : '-'.$suffix);
    }

    /**
     * The workspace the jobs of this run share on this PHP version.
     */
    public function workspace(): string
    {
        return 'hub-ws-'.$this->runId.'-php'.str_replace('.', '', $this->php);
    }
}
