<?php

namespace Tests\Concerns;

use App\Enums\ProjectRole;
use App\Models\PipelineRun;
use App\Models\Project;
use App\Models\Repository;
use App\Models\User;
use App\Services\Git\GitRepository;
use App\Services\Pipelines\PipelineTrigger;
use Illuminate\Support\Facades\File;

/**
 * A project with a repository, and pipelines turned on with the local
 * executor: the steps really run, on this machine, in a temporary directory.
 */
trait WithPipelines
{
    protected Project $project;

    protected Repository $repository;

    private string $pipelinesPath;

    protected function setUpPipelines(): void
    {
        $this->pipelinesPath = sys_get_temp_dir().'/hub-pipelines-'.bin2hex(random_bytes(8));

        config([
            'hub.pipelines.enabled' => true,
            'hub.pipelines.executor' => 'local',
            'hub.pipelines.path' => $this->pipelinesPath,
        ]);

        $this->project = Project::factory()->create(['slug' => 'shop']);
        $this->repository = $this->project->repositories()->create(['name' => 'api', 'slug' => 'api']);

        GitRepository::init($this->repository->storagePath())
            ->commitFile('main', null, 'README.md', "# api\n", 'Initial commit', 'Ada', 'ada@example.test');

        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->pipelinesPath));
    }

    protected function member(ProjectRole $role): User
    {
        $user = User::factory()->create();
        $this->project->addMember($user, $role);

        return $user;
    }

    /**
     * Commit a .hub.yml (or another file) on a branch and return the new commit.
     */
    protected function commit(string $content, string $message = 'Add the pipeline', string $branch = 'main', string $path = '.hub.yml'): string
    {
        $git = $this->repository->git();
        $parent = $git->resolveCommit($branch);

        $git->commitFile($branch, $parent ?? $git->resolveCommit('main'), $path, $content, $message, 'Ada', 'ada@example.test', $parent === null);

        return (string) $git->resolveCommit($branch);
    }

    /**
     * Commit a .hub.yml and run its pipeline, as a push of that commit would.
     */
    protected function runPipeline(string $yaml, string $message = 'Add the pipeline'): PipelineRun
    {
        $commit = $this->commit($yaml, $message);
        $run = app(PipelineTrigger::class)->start($this->repository, null, 'main', 'branch', $commit, 'push');

        $this->assertNotNull($run, 'No pipeline was started.');

        return $run->fresh();
    }

    /**
     * The log of the step with this name, in the first job that has one.
     */
    protected function logOf(PipelineRun $run, string $step): string
    {
        foreach ($run->jobs as $job) {
            foreach ($job->steps as $candidate) {
                if ($candidate->name === $step) {
                    return (string) $candidate->log;
                }
            }
        }

        $this->fail('The run has no step named '.$step.'.');
    }
}
