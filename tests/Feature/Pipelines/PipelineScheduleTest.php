<?php

namespace Tests\Feature\Pipelines;

use App\Enums\PipelineStatus;
use App\Enums\ProjectRole;
use App\Models\PipelineSchedule;
use App\Services\Git\PushRecorder;
use App\Services\Pipelines\PipelineConfig;
use App\Services\Pipelines\PipelineConfigException;
use App\Services\RepositoryEditor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\WithPipelines;
use Tests\TestCase;

class PipelineScheduleTest extends TestCase
{
    use RefreshDatabase, WithPipelines;

    private const FILE = "stages:\n  test:\n    - run: echo hello\n";

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-10 12:00:30');
        $this->setUpPipelines();
        Queue::fake();
    }

    private function push(string $content, string $branch = 'main'): void
    {
        $before = $this->repository->git()->refs();
        $this->commit($content, branch: $branch);
        app(PushRecorder::class)->record($this->repository, $this->member(ProjectRole::Developer), $before);
    }

    public function test_the_file_of_the_default_branch_says_when_a_pipeline_runs(): void
    {
        $this->push(self::FILE."schedule:\n  - 0 3 * * *\n  - { cron: \"30 8 * * 1\", branch: develop, timezone: Europe/Rome }\n");
        $this->push(self::FILE."schedule: 0 5 * * *\n", 'feature');

        $this->assertSame([['0 3 * * *', 'UTC', null, '2027-01-11 03:00:00'], ['30 8 * * 1', 'Europe/Rome', 'develop', '2027-01-11 07:30:00']],
            PipelineSchedule::orderBy('id')->get()->map(fn (PipelineSchedule $schedule) => [$schedule->cron, $schedule->timezone, $schedule->branch, $schedule->next_at->toDateTimeString()])->all());

        // A push that leaves it alone does not move it, and one that takes it away takes it away
        $kept = PipelineSchedule::first()->id;
        $this->push("# more\n".self::FILE."schedule: 0 3 * * *\n");
        $this->assertSame([$kept], PipelineSchedule::pluck('id')->all());

        app(RepositoryEditor::class)->update($this->repository, ['default_branch' => 'feature'], $this->member(ProjectRole::Owner));
        $this->assertSame(['0 5 * * *'], PipelineSchedule::pluck('cron')->all());

        $this->push(self::FILE."schedule: whenever\n", 'feature');
        $this->assertSame(0, PipelineSchedule::count());
    }

    public function test_what_is_due_runs_once_and_not_behind_itself(): void
    {
        $this->push(self::FILE."schedule: 0 * * * *\n");
        $this->repository->pipelineRuns()->delete();

        $this->artisan('hub:pipelines-schedule')->assertSuccessful();
        $this->assertSame(0, $this->repository->pipelineRuns()->count());

        $this->travelTo('2027-01-10 13:00:05');
        $this->artisan('hub:pipelines-schedule')->expectsOutput('shop/api: pipeline #1')->assertSuccessful();
        $this->artisan('hub:pipelines-schedule')->assertSuccessful();
        $run = $this->repository->pipelineRuns()->sole();
        $this->assertSame(['schedule', 'main', null], [$run->trigger, $run->ref, $run->user_id]);

        // It is still going an hour later
        $this->travelTo('2027-01-10 14:00:05');
        $this->artisan('hub:pipelines-schedule')->assertSuccessful();
        $this->assertSame(1, $this->repository->pipelineRuns()->count());

        // The server was off for a day: one run, and not one for every hour
        $run->finish(PipelineStatus::Passed);
        $this->travelTo('2027-01-11 16:30:00');
        $this->artisan('hub:pipelines-schedule')->assertSuccessful();
        $this->assertSame(2, $this->repository->pipelineRuns()->count());
        $this->assertSame('2027-01-11 17:00:00', PipelineSchedule::sole()->next_at->toDateTimeString());

        $this->actingAs($this->member(ProjectRole::Reporter))->get('/projects/shop/api/pipelines')
            ->assertInertia(fn ($page) => $page->where('schedules.0.cron', '0 * * * *')->where('schedules.0.branch', 'main')->where('runs.0.trigger', 'Schedule'));
    }

    #[DataProvider('mistakes')]
    public function test_a_mistake_is_explained(string $yaml, string $says): void
    {
        try {
            PipelineConfig::parse(self::FILE.$yaml);
            $this->fail('The file was accepted.');
        } catch (PipelineConfigException $e) {
            $this->assertStringContainsString($says, $e->getMessage());
        }
    }

    /** @return array<string, array{string, string}> */
    public static function mistakes(): array
    {
        return [
            'not a time' => ['schedule: every night', '"every night" is not a time'],
            'six fields' => ['schedule: 0 0 3 * * *', 'is not a time'],
            'too often' => ['schedule: "*/5 * * * *"', 'runs too often'],
            'an unknown zone' => ['schedule: { cron: 0 3 * * *, timezone: Rome }', '"Rome" is not a time zone'],
            'an unknown key' => ['schedule: { cron: 0 3 * * *, on: main }', 'schedule: write a line of cron'],
            'an absolute path' => ['artifacts: { app: /etc/passwd }', '"/etc/passwd" is not a path of the repository'],
            'a path that climbs' => ['artifacts: { app: dist/../../x }', 'is not a path of the repository'],
            'a command' => ['artifacts: { app: "$(id)" }', 'is not a path of the repository'],
            'an option of tar' => ['artifacts: { app: --checkpoint=1 }', 'is not a path of the repository'],
            'too many days' => ['artifacts: { app: { paths: [x], days: 400 } }', 'days is a number from 1 to 90'],
            'no name' => ['artifacts: [dist/]', 'give each one a name'],
        ];
    }
}
