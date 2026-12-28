<?php

namespace Tests\Feature\Pipelines;

use App\Enums\PipelineStatus;
use App\Models\PipelineRun;
use App\Models\Secret;
use App\Services\Pipelines\Executors\Executor;
use App\Services\Pipelines\Executors\JobContext;
use App\Services\Pipelines\LogBuffer;
use App\Services\Pipelines\PipelineRunner;
use App\Services\Pipelines\PipelineTrigger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\WithPipelines;
use Tests\TestCase;

/**
 * Pipelines run for real here, with the local executor: the steps are
 * shell commands on this machine, in a temporary workspace.
 */
class PipelineRunTest extends TestCase
{
    use RefreshDatabase, WithPipelines;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPipelines();
    }

    public function test_a_pipeline_runs_its_stages_in_order_and_passes(): void
    {
        $run = $this->runPipeline(<<<'YAML'
            env:
              GREETING: hello
            stages:
              build:
                - run: 'echo "$GREETING from $HUB_STAGE on $HUB_REF" && cat README.md && echo built > artifact.txt'
              test:
                - run: { name: Read the artifact, command: "cat artifact.txt && test \"$CI\" = true" }
                - run: echo "commit $HUB_COMMIT run $HUB_RUN"
            YAML);

        $this->assertSame(PipelineStatus::Passed, $run->status);
        $this->assertNull($run->error);
        $this->assertSame(1, $run->number);
        $this->assertNotNull($run->started_at);
        $this->assertNotNull($run->finished_at);
        $this->assertSame(['build', 'test'], $run->jobs->pluck('stage')->all());
        $this->assertSame(['passed', 'passed'], $run->jobs->map(fn ($job) => $job->status->value)->all());

        $this->assertStringContainsString("hello from build on main\n# api\n", $this->logOf($run, 'run'));
        // The second stage finds what the first one left in the workspace.
        $this->assertSame("built\n", $this->logOf($run, 'Read the artifact'));
        $this->assertStringContainsString('Workspace ready', $this->logOf($run, PipelineRunner::SETUP));
        $this->assertStringContainsString('commit '.$run->commit_sha.' run 1', (string) $run->jobs[1]->steps[2]->log);

        // Nothing is left on disk when the run is over.
        $this->assertSame([], glob(config('hub.pipelines.path').'/workspaces/*'));
    }

    public function test_a_failing_step_stops_its_job_and_the_stages_after_it(): void
    {
        $run = $this->runPipeline(<<<'YAML'
            stages:
              test:
                - run: echo before
                - run: { name: Break, command: "echo broken >&2; exit 3" }
                - run: { name: Never, command: "echo never" }
              deploy-check:
                - run: echo unreachable
            YAML);

        $this->assertSame(PipelineStatus::Failed, $run->status);

        [$test, $later] = $run->jobs;
        $this->assertSame(['passed', 'passed', 'failed', 'skipped'], $test->steps->map(fn ($step) => $step->status->value)->all());
        $this->assertSame(3, $test->steps[2]->exit_code);
        $this->assertSame("broken\n", $test->steps[2]->log);
        $this->assertSame(PipelineStatus::Failed, $test->status);
        $this->assertSame(PipelineStatus::Skipped, $later->status);
        $this->assertSame(['skipped', 'skipped'], $later->steps->map(fn ($step) => $step->status->value)->all());
    }

    public function test_every_php_version_gets_its_own_jobs_and_workspace(): void
    {
        $run = $this->runPipeline(<<<'YAML'
            php: [8.3, 8.4]
            stages:
              build:
                - run: echo "$HUB_PHP" > version.txt
              test:
                - run: test "$(cat version.txt)" = "$HUB_PHP"
            YAML);

        $this->assertSame(PipelineStatus::Passed, $run->status);
        $this->assertSame([['build', '8.3'], ['build', '8.4'], ['test', '8.3'], ['test', '8.4']], $run->jobs->map(fn ($job) => [$job->stage, $job->php])->all());
    }

    public function test_a_step_gets_the_secrets_it_asks_for_and_its_log_hides_them(): void
    {
        $secret = new Secret(['name' => 'STRIPE_KEY', 'value' => 'gateway-key-7f3a91c2e410fa36']);
        $this->project->secrets()->save($secret);
        $this->project->secrets()->save(new Secret(['name' => 'UNUSED', 'value' => 'not-for-this-pipeline']));

        $run = $this->runPipeline(<<<'YAML'
            secrets: [STRIPE_KEY]
            stages:
              test:
                - run: 'test "$STRIPE_KEY" = gateway-key-7f3a91c2e410fa36 && echo "the key is $STRIPE_KEY." && echo "unused: [${UNUSED:-}]"'
            YAML);

        $this->assertSame(PipelineStatus::Passed, $run->status);
        $this->assertSame('the key is '.LogBuffer::MASK.".\nunused: []\n", $this->logOf($run, 'run'));

        // Stored encrypted, and never part of what a model shows.
        $this->assertStringNotContainsString('gateway-key', (string) $secret->getRawOriginal('value'));
        $this->assertArrayNotHasKey('value', $secret->toArray());
    }

    public function test_a_missing_secret_stops_the_run_before_it_starts(): void
    {
        $run = $this->runPipeline("secrets: [STRIPE_KEY]\nstages:\n  test:\n    - run: echo never\n");

        $this->assertSame(PipelineStatus::Failed, $run->status);
        $this->assertStringContainsString('no secret named STRIPE_KEY', $run->error);
        $this->assertSame(['skipped', 'skipped'], $run->jobs[0]->steps->map(fn ($step) => $step->status->value)->all());
    }

    public function test_a_step_that_takes_too_long_is_stopped(): void
    {
        config(['hub.pipelines.step_timeout' => 1]);

        $run = $this->runPipeline("stages:\n  test:\n    - run: echo started; sleep 30; echo finished\n");
        $step = $run->jobs[0]->steps[1];

        $this->assertSame(PipelineStatus::Failed, $run->status);
        $this->assertSame(PipelineStatus::Failed, $step->status);
        $this->assertNull($step->exit_code);
        $this->assertStringContainsString("started\nStopped: the step ran for more than", $step->log);
        $this->assertStringNotContainsString('finished', $step->log);
    }

    public function test_a_long_log_stops_at_its_limit(): void
    {
        config(['hub.pipelines.max_log_bytes' => 2000]);

        $run = $this->runPipeline("stages:\n  test:\n    - run: 'i=0; while [ \$i -lt 500 ]; do echo \"line \$i of a long log\"; i=\$((i+1)); done'\n");
        $log = $this->logOf($run, 'run');

        $this->assertSame(PipelineStatus::Passed, $run->status);
        $this->assertLessThan(2200, strlen($log));
        $this->assertStringEndsWith("[The log stops here: it reached 2 KB.]\n", $log);
    }

    public function test_colours_and_progress_bars_are_cleaned_from_the_log(): void
    {
        $run = $this->runPipeline("stages:\n  test:\n    - run: 'printf \"\\\\033[32mgreen\\\\033[0m\\\\n10%%\\\\r50%%\\\\r100%%\\\\ndone\\\\r\\\\n\"'\n");

        $this->assertSame("green\n100%\ndone\n", $this->logOf($run, 'run'));
    }

    public function test_the_local_executor_has_no_services_and_refuses_production(): void
    {
        $run = $this->runPipeline("services: [redis]\nstages:\n  test:\n    - run: echo never\n");

        $this->assertSame(PipelineStatus::Failed, $run->status);
        $this->assertStringContainsString('The local executor has no services', $this->logOf($run, PipelineRunner::SETUP));

        $this->app->detectEnvironment(fn () => 'production');
        $run = $this->runPipeline("stages:\n  test:\n    - run: echo never\n", 'Second try');

        $this->assertSame(PipelineStatus::Failed, $run->status);
        $this->assertStringContainsString('not for production', $this->logOf($run, PipelineRunner::SETUP));
        $this->assertSame(PipelineStatus::Skipped, $run->jobs[0]->steps[1]->status);
    }

    public function test_the_steps_see_nothing_of_hubs_own_environment(): void
    {
        putenv('HUB_TEST_LEAK=from-the-server');
        $_ENV['APP_KEY_COPY'] = 'from-the-server';

        try {
            $run = $this->runPipeline("stages:\n  test:\n    - run: 'echo \"[\${HUB_TEST_LEAK:-}][\${APP_KEY_COPY:-}][\${APP_KEY:-}][\${DB_DATABASE:-}]\"'\n");
        } finally {
            putenv('HUB_TEST_LEAK');
            unset($_ENV['APP_KEY_COPY']);
        }

        $this->assertSame("[][][][]\n", $this->logOf($run, 'run'));
    }

    public function test_a_run_can_be_canceled_while_it_runs(): void
    {
        Queue::fake();
        $run = $this->runPipeline("stages:\n  test:\n    - run: sleep 30\n    - run: echo never\n  later:\n    - run: echo never\n");
        $this->assertSame(PipelineStatus::Queued, $run->status);

        // An executor whose first command asks for the cancel, as a person would from the page.
        $executor = new class implements Executor
        {
            public int $closed = 0;

            public int $finished = 0;

            public function open(JobContext $job, callable $log, callable $stop): void
            {
                $log('ready');
            }

            public function exec(JobContext $job, string $script, callable $output, callable $stop, int $timeout): array
            {
                $output("working\n");
                PipelineRun::whereKey($job->runId)->update(['cancel_requested_at' => now()]);

                for ($i = 0; $i < 100 && ! $stop(); $i++) {
                    usleep(50_000);
                }

                return ['exit' => null, 'reason' => 'stopped'];
            }

            public function workspace(JobContext $job): string
            {
                return '/workspace';
            }

            public function reportsDirectory(JobContext $job): string
            {
                return '/reports';
            }

            public function reports(JobContext $job, int $maxBytes): array
            {
                return [];
            }

            public function collect(JobContext $job, array $paths, string $to, int $maxBytes): ?string
            {
                return null;
            }

            public function prune(array $projects): void {}

            public function close(JobContext $job): void
            {
                $this->closed++;
            }

            public function finish(PipelineRun $run): void
            {
                $this->finished++;
            }
        };

        (new PipelineRunner($executor))->run($run);
        $run = $run->fresh();

        $this->assertSame(PipelineStatus::Canceled, $run->status);
        $this->assertSame(['passed', 'canceled', 'canceled'], $run->jobs[0]->steps->map(fn ($step) => $step->status->value)->all());
        $this->assertSame("working\nCanceled.\n", $run->jobs[0]->steps[1]->log);
        $this->assertSame(PipelineStatus::Canceled, $run->jobs[1]->status);
        $this->assertSame([1, 1], [$executor->closed, $executor->finished]);
    }

    public function test_a_run_is_taken_by_one_runner_only(): void
    {
        Queue::fake();
        $run = $this->runPipeline("stages:\n  test:\n    - run: echo once\n");

        (new PipelineRunner)->run($run);
        $first = $run->fresh()->finished_at;
        (new PipelineRunner)->run($run->fresh());

        $this->assertSame(PipelineStatus::Passed, $run->fresh()->status);
        $this->assertEquals($first, $run->fresh()->finished_at);
        $this->assertSame("once\n", $this->logOf($run->fresh(), 'run'));
    }

    public function test_runs_a_dead_runner_left_are_failed(): void
    {
        Queue::fake();
        $run = $this->runPipeline("stages:\n  test:\n    - run: echo never\n");

        $run->forceFill(['status' => PipelineStatus::Running, 'started_at' => now()->subHour(), 'heartbeat_at' => now()->subSeconds(PipelineRunner::SILENCE + 5)])->save();
        $run->jobs[0]->forceFill(['status' => PipelineStatus::Running])->save();

        $alive = app(PipelineTrigger::class)->start($this->repository, null, 'main', 'branch', $run->commit_sha, 'manual');
        $alive->forceFill(['status' => PipelineStatus::Running, 'heartbeat_at' => now()])->save();

        $this->artisan('hub:pipelines-reap')->expectsOutputToContain('1 run was left behind')->assertSuccessful();

        $this->assertSame(PipelineStatus::Failed, $run->fresh()->status);
        $this->assertStringContainsString('The runner stopped', $run->fresh()->error);
        $this->assertSame(PipelineStatus::Canceled, $run->fresh()->jobs[0]->status);
        $this->assertSame(PipelineStatus::Running, $alive->fresh()->status);

        $this->artisan('hub:pipelines-reap --all')->assertSuccessful();
        $this->assertSame(PipelineStatus::Failed, $alive->fresh()->status);
    }
}
