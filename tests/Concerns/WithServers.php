<?php

namespace Tests\Concerns;

use App\Enums\PipelineStatus;
use App\Jobs\AdvanceDeployment;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\PipelineRun;
use App\Models\Server;
use App\Services\Deployments\Deployer;
use Illuminate\Support\Facades\Bus;

/**
 * A repository with a deploy section and a server that carries it out. The
 * releases go on when a test says so, instead of when the worker would.
 */
trait WithServers
{
    use WithBranches;

    protected FakeCipi $cipi;

    protected Server $server;

    protected function setUpServers(): void
    {
        Bus::fake([AdvanceDeployment::class]);
        $this->setUpBranches();
        $this->server = Server::create(['name' => 'prod-01', 'url' => 'https://cipi.example.test', 'token' => 'cipi-token', 'all_projects' => true]);
        $this->cipi = FakeCipi::start('https://cipi.example.test', 'cipi-token', fn (string $repository, string $branch) => $this->repository->git()->branchCommit($branch));
        $this->cipi->app('shop', $this->repository->cloneUrl());
    }

    /** Commit a .hub.yml with this deploy section on the default branch. */
    protected function deploySection(string $yaml): string
    {
        return $this->commit('main', '.hub.yml', "stages:\n  test:\n    - run: echo ok\ndeploy:\n".preg_replace('/^/m', '  ', rtrim($yaml))."\n", 'Say where it goes');
    }

    /** The pipeline of a commit, as it would end. */
    protected function pipeline(string $commit, string $ref = 'main', PipelineStatus $status = PipelineStatus::Passed, string $type = 'branch', string $trigger = 'push'): PipelineRun
    {
        $run = PipelineRun::start($this->repository, $this->developer, ['trigger' => $trigger, 'ref' => $ref, 'ref_type' => $type, 'commit_sha' => $commit, 'status' => PipelineStatus::Running]);
        $run->finish($status);

        return $run->fresh();
    }

    protected function environment(string $name = 'production'): Environment
    {
        return Environment::with('repository.project')->firstWhere('name', $name);
    }

    protected function last(): Deployment
    {
        return Deployment::latest('id')->firstOrFail();
    }

    /** Do what the worker would, until there is nothing more to do. */
    protected function work(int $turns = 40): void
    {
        for ($i = 0; $i < $turns; $i++) {
            $open = Deployment::whereIn('status', ['checking', 'queued', 'running'])->orderBy('id')->get();

            if ($open->isEmpty()) {
                return;
            }

            $open->each(fn (Deployment $deployment) => app(Deployer::class)->advance($deployment));
        }
    }
}
