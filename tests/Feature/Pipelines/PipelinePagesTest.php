<?php

namespace Tests\Feature\Pipelines;

use App\Enums\PipelineStatus;
use App\Enums\ProjectRole;
use App\Models\PipelineRun;
use App\Models\User;
use App\Services\Git\GitRepository;
use App\Services\Pipelines\PipelineRunner;
use App\Services\Pipelines\PipelineTrigger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Process\Process;
use Tests\Concerns\WithPipelines;
use Tests\TestCase;

class PipelinePagesTest extends TestCase
{
    use RefreshDatabase, WithPipelines;

    private const YAML = "secrets: []\nstages:\n  build:\n    - run: echo building\n  test:\n    - run: { name: Tests, command: \"echo one; echo two\" }\ndeploy:\n  production:\n    target: cipi://prod-01/api\n";

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPipelines();
    }

    public function test_the_list_says_when_pipelines_are_off_and_when_there_is_no_file(): void
    {
        $user = $this->member(ProjectRole::Reporter);

        $this->actingAs($user)->get('/projects/shop/api/pipelines')->assertInertia(fn (Assert $page) => $page
            ->component('pipelines/index')
            ->where('enabled', true)
            ->where('has_file', false)
            ->where('file', '.hub.yml')
            ->where('default_branch', 'main')
            ->where('can.write', false)
            ->has('runs', 0));

        config(['hub.pipelines.enabled' => false]);
        $this->commit(self::YAML);

        $this->actingAs($user)->get('/projects/shop/api/pipelines')->assertInertia(fn (Assert $page) => $page
            ->where('enabled', false)
            ->where('has_file', true));
    }

    public function test_a_run_is_listed_and_shown_with_its_jobs_steps_and_logs(): void
    {
        $run = $this->runPipeline(self::YAML);
        $user = $this->member(ProjectRole::Reporter);

        $this->actingAs($user)->get('/projects/shop/api/pipelines')->assertInertia(fn (Assert $page) => $page
            ->has('runs', 1)
            ->where('runs.0.number', 1)
            ->where('runs.0.status', 'passed')
            ->where('runs.0.trigger', 'Push')
            ->where('runs.0.commit.subject', 'Add the pipeline')
            ->where('runs.0.invalid', false));

        $this->actingAs($user)->get('/projects/shop/api/pipelines/1')->assertInertia(fn (Assert $page) => $page
            ->component('pipelines/show')
            ->where('run.status', 'passed')
            // It went nowhere: its server is not known here
            ->has('run.deployments', 0)
            ->where('run.stalled', false)
            ->has('run.jobs', 2)
            ->where('run.jobs.1.stage', 'test')
            ->where('run.jobs.1.steps.0.setup', true)
            ->where('run.jobs.1.steps.1.name', 'Tests')
            ->where('run.jobs.1.steps.1.command', 'echo one; echo two')
            ->where('run.jobs.1.steps.1.status', 'passed')
            ->where('run.jobs.1.steps.1.exit_code', 0)
            // The logs are not part of the page: each one is fetched when its step is opened.
            ->missing('run.jobs.1.steps.1.log'));

        $step = $run->jobs[1]->steps[1];

        $this->actingAs($user)->getJson('/projects/shop/api/pipelines/1/steps/'.$step->id)
            ->assertOk()->assertExactJson(['status' => 'passed', 'log' => "one\ntwo\n", 'cut' => false]);

        $download = $this->actingAs($user)->get('/projects/shop/api/pipelines/1/steps/'.$step->id.'?download=1')->assertOk();
        $this->assertSame("one\ntwo\n", $download->getContent());
        $this->assertStringContainsString('attachment; filename="api-1-', $download->headers->get('Content-Disposition'));

        $this->actingAs($user)->get('/projects/shop/api/pipelines/2')->assertNotFound();
        $this->actingAs($user)->getJson('/projects/shop/api/pipelines/1/steps/999999')->assertNotFound();
    }

    public function test_a_step_of_another_repository_is_not_served(): void
    {
        $run = $this->runPipeline(self::YAML);
        $other = $this->project->repositories()->create(['name' => 'web', 'slug' => 'web']);
        GitRepository::init($other->storagePath())->commitFile('main', null, '.hub.yml', self::YAML, 'Start', 'Ada', 'ada@example.test');
        $foreign = app(PipelineTrigger::class)->start($other, null, 'main', 'branch', $other->git()->resolveCommit('main'), 'manual')->fresh();

        $this->assertSame(1, $foreign->number);

        $this->actingAs($this->member(ProjectRole::Reporter))
            ->getJson('/projects/shop/api/pipelines/1/steps/'.$foreign->jobs[0]->steps[1]->id)->assertNotFound();
    }

    public function test_people_outside_the_project_see_nothing(): void
    {
        $this->runPipeline(self::YAML);
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->get('/projects/shop/api/pipelines')->assertNotFound();
        $this->actingAs($stranger)->get('/projects/shop/api/pipelines/1')->assertNotFound();
        $this->actingAs($stranger)->post('/projects/shop/api/pipelines/1/rerun')->assertNotFound();
        $this->actingAs($stranger)->get('/projects/shop/secrets')->assertNotFound();
        $this->post('/logout');
        $this->get('/projects/shop/api/pipelines')->assertRedirect('/login');
    }

    public function test_a_run_is_started_by_hand_by_those_who_can_push(): void
    {
        Queue::fake();
        $withoutFile = (string) $this->repository->git()->resolveCommit('main');
        $this->commit(self::YAML);

        $this->actingAs($this->member(ProjectRole::Reporter))->post('/projects/shop/api/pipelines', ['branch' => 'main'])->assertForbidden();

        $developer = $this->member(ProjectRole::Developer);
        $this->actingAs($developer)->post('/projects/shop/api/pipelines', ['branch' => 'main'])->assertRedirect('/projects/shop/api/pipelines/1');
        $this->actingAs($developer)->post('/projects/shop/api/pipelines', ['branch' => 'nope'])->assertSessionHasErrors('branch');

        $run = PipelineRun::sole();
        $this->assertSame(['manual', $developer->id, PipelineStatus::Queued], [$run->trigger, $run->user_id, $run->status]);

        // A branch without the file says so instead of starting nothing in silence.
        (new Process(['git', '--git-dir', $this->repository->storagePath(), 'branch', 'bare', $withoutFile]))->mustRun();
        $this->actingAs($developer)->post('/projects/shop/api/pipelines', ['branch' => 'bare'])->assertSessionHasErrors('branch');
        $this->assertSame(1, PipelineRun::count());

        config(['hub.pipelines.enabled' => false]);
        $this->actingAs($developer)->post('/projects/shop/api/pipelines', ['branch' => 'main'])->assertStatus(409);
    }

    public function test_a_queued_run_is_canceled_at_once_and_a_running_one_is_asked_to_stop(): void
    {
        Queue::fake();
        $this->commit(self::YAML);
        $developer = $this->member(ProjectRole::Developer);
        $trigger = app(PipelineTrigger::class);
        $commit = $this->repository->git()->resolveCommit('main');

        $queued = $trigger->start($this->repository, null, 'main', 'branch', $commit, 'manual');
        $running = $trigger->start($this->repository, null, 'main', 'branch', $commit, 'manual');
        $running->forceFill(['status' => PipelineStatus::Running])->save();

        $this->actingAs($this->member(ProjectRole::Reporter))->post('/projects/shop/api/pipelines/1/cancel')->assertForbidden();
        $this->actingAs($developer)->post('/projects/shop/api/pipelines/1/cancel')->assertRedirect();
        $this->actingAs($developer)->post('/projects/shop/api/pipelines/2/cancel')->assertRedirect();

        $this->assertSame(PipelineStatus::Canceled, $queued->fresh()->status);
        $this->assertSame(['canceled', 'canceled'], $queued->fresh()->jobs->map(fn ($job) => $job->status->value)->all());
        $this->assertSame(PipelineStatus::Running, $running->fresh()->status);
        $this->assertNotNull($running->fresh()->cancel_requested_at);

        $this->actingAs($developer)->get('/projects/shop/api/pipelines/2')->assertInertia(fn (Assert $page) => $page->where('run.canceling', true));

        // The runner does not pick up a run that was canceled while it waited.
        (new PipelineRunner)->run($queued->fresh());
        $this->assertSame(PipelineStatus::Canceled, $queued->fresh()->status);
    }

    public function test_a_run_can_be_repeated(): void
    {
        $this->runPipeline(self::YAML);
        $developer = $this->member(ProjectRole::Developer);

        $this->actingAs($this->member(ProjectRole::Reporter))->post('/projects/shop/api/pipelines/1/rerun')->assertForbidden();
        $this->actingAs($developer)->post('/projects/shop/api/pipelines/1/rerun')->assertRedirect('/projects/shop/api/pipelines/2');

        $again = PipelineRun::where('number', 2)->sole();
        $this->assertSame(['rerun', 'main', $developer->id, PipelineStatus::Passed], [$again->trigger, $again->ref, $again->user_id, $again->status]);
        $this->assertSame(PipelineRun::where('number', 1)->value('commit_sha'), $again->commit_sha);
    }

    public function test_a_run_with_a_bad_file_shows_its_problems(): void
    {
        $this->runPipeline("stages:\n  test:\n    - rspec\n");

        $this->actingAs($this->member(ProjectRole::Reporter))->get('/projects/shop/api/pipelines/1')->assertInertia(fn (Assert $page) => $page
            ->where('run.status', 'failed')
            ->where('run.invalid', true)
            ->where('run.error', fn (string $error) => str_contains($error, '"rspec" is not a step'))
            ->has('run.jobs', 0));
    }
}
