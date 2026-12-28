<?php

namespace Tests\Feature\Pipelines;

use App\Enums\PipelineStatus;
use App\Enums\ProjectRole;
use App\Jobs\RunPipeline;
use App\Models\PipelineRun;
use App\Services\Pipelines\PipelineRunner;
use App\Services\Pipelines\PipelineTrigger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;
use Tests\Concerns\WithPipelines;
use Tests\TestCase;

class PipelineTriggerTest extends TestCase
{
    use RefreshDatabase, WithPipelines;

    private const YAML = "stages:\n  test:\n    - run: echo ok\n";

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPipelines();
        Queue::fake();
    }

    public function test_a_push_starts_one_run_for_every_branch_and_tag_it_moved(): void
    {
        $git = $this->repository->git();
        $before = $git->refs();

        $main = $this->commit(self::YAML);
        $feature = $this->commit(self::YAML."# on a branch\n", 'Tune the pipeline', 'feature/refunds');
        (new Process(['git', '--git-dir', $this->repository->storagePath(), 'tag', 'v1.0.0', $main]))->mustRun();
        (new Process(['git', '--git-dir', $this->repository->storagePath(), '-c', 'user.name=Ada', '-c', 'user.email=ada@example.test', 'tag', '-a', 'v1.0.1', '-m', 'Annotated', $main]))->mustRun();

        $user = $this->member(ProjectRole::Developer);
        $runs = app(PipelineTrigger::class)->pushed($this->repository, $user, $before, $git->refs());

        $this->assertSame([
            ['branch', 'feature/refunds', $feature, 'Tune the pipeline'],
            ['branch', 'main', $main, 'Add the pipeline'],
            ['tag', 'v1.0.0', $main, 'Add the pipeline'],
            ['tag', 'v1.0.1', $main, 'Add the pipeline'],
        ], array_map(fn (PipelineRun $run) => [$run->ref_type, $run->ref, $run->commit_sha, $run->commit_subject], $runs));

        $this->assertSame([1, 2, 3, 4], array_map(fn (PipelineRun $run) => $run->number, $runs));
        $this->assertSame($user->id, $runs[0]->user_id);
        $this->assertSame('push', $runs[0]->trigger);
        $this->assertSame(PipelineStatus::Queued, $runs[0]->status);
        $this->assertSame([PipelineRunner::SETUP, 'run'], $runs[0]->jobs[0]->steps->pluck('name')->all());
        Queue::assertPushedOn(PipelineTrigger::QUEUE, RunPipeline::class);
        Queue::assertPushed(RunPipeline::class, 4);

        // Pushing again without moving anything starts nothing.
        $this->assertSame([], app(PipelineTrigger::class)->pushed($this->repository, $user, $git->refs(), $git->refs()));
    }

    public function test_a_push_of_many_refs_starts_a_limited_number_of_runs(): void
    {
        config(['hub.pipelines.max_runs_per_push' => 2]);
        $commit = $this->commit(self::YAML);

        $runs = app(PipelineTrigger::class)->pushed($this->repository, null, [], [
            'refs/heads/a' => $commit, 'refs/heads/b' => $commit, 'refs/heads/c' => $commit,
        ]);

        $this->assertCount(2, $runs);
    }

    public function test_nothing_starts_without_a_file_or_when_the_message_says_to_skip(): void
    {
        $trigger = app(PipelineTrigger::class);
        $git = $this->repository->git();

        $this->assertNull($trigger->start($this->repository, null, 'main', 'branch', $git->resolveCommit('main'), 'push'));

        $skipped = $this->commit(self::YAML, 'Fix a typo [skip ci]');
        $this->assertNull($trigger->start($this->repository, null, 'main', 'branch', $skipped, 'push'));
        // Asked for by hand, the same commit runs.
        $this->assertNotNull($trigger->start($this->repository, null, 'main', 'branch', $skipped, 'manual'));

        config(['hub.pipelines.enabled' => false]);
        $this->assertNull($trigger->start($this->repository, null, 'main', 'branch', $skipped, 'manual'));
        $this->assertSame([], $trigger->pushed($this->repository, null, [], $git->refs()));
        $this->assertSame(1, PipelineRun::count());
    }

    public function test_a_file_that_cannot_be_read_gets_a_failed_run_that_says_why(): void
    {
        $commit = $this->commit("stages:\n  test:\n    - rspec\n    - pest: { parallel: maybe }\n");
        $run = app(PipelineTrigger::class)->start($this->repository, null, 'main', 'branch', $commit, 'push');

        $this->assertSame(PipelineStatus::Failed, $run->status);
        $this->assertNull($run->config);
        $this->assertNotNull($run->finished_at);
        $this->assertStringContainsString('"rspec" is not a step', $run->error);
        $this->assertStringContainsString('parallel is true or false', $run->error);
        $this->assertCount(0, $run->jobs);
        Queue::assertNothingPushed();
    }

    public function test_a_commit_from_the_web_editor_starts_a_run(): void
    {
        $base = $this->commit(self::YAML);
        $user = $this->member(ProjectRole::Developer);

        $this->actingAs($user)->put('/projects/shop/api/edit/main/README.md', [
            'content' => "# api\n\nNow with a pipeline.\n", 'message' => 'Describe the pipeline', 'target' => 'current', 'base' => $base,
        ])->assertRedirect();

        $run = PipelineRun::sole();

        $this->assertSame(['editor', 'main', 'Describe the pipeline', $user->id], [$run->trigger, $run->ref, $run->commit_subject, $run->user_id]);
        $this->assertSame($this->repository->git()->resolveCommit('main'), $run->commit_sha);
    }

    public function test_the_refs_of_a_repository_name_the_commit_of_every_branch_and_tag(): void
    {
        $git = $this->repository->git();
        $main = $git->resolveCommit('main');
        (new Process(['git', '--git-dir', $this->repository->storagePath(), '-c', 'user.name=Ada', '-c', 'user.email=ada@example.test', 'tag', '-a', 'v2', '-m', 'Annotated', $main]))->mustRun();

        $this->assertSame(['refs/heads/main' => $main, 'refs/tags/v2' => $main], $git->refs());
    }
}
