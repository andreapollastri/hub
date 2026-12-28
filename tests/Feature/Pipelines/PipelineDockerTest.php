<?php

namespace Tests\Feature\Pipelines;

use App\Enums\PipelineStatus;
use App\Models\Secret;
use App\Services\Pipelines\PipelineRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;
use Tests\Concerns\WithPipelines;
use Tests\TestCase;

/**
 * The docker executor against a real Docker: containers, a service, the
 * workspace volume, the limits and the cleaning up.
 *
 * It needs Docker and pulls two small images, so it runs only when asked:
 *
 *     HUB_TEST_DOCKER=1 php artisan test --group=docker
 */
#[Group('docker')]
class PipelineDockerTest extends TestCase
{
    use RefreshDatabase, WithPipelines;

    protected function setUp(): void
    {
        parent::setUp();

        if (! env('HUB_TEST_DOCKER')) {
            $this->markTestSkipped('Set HUB_TEST_DOCKER=1 to test the docker executor against a real Docker.');
        }

        $this->setUpPipelines();

        config([
            'hub.pipelines.executor' => 'docker',
            // A stock image, so that the test does not have to build Hub's own.
            'hub.pipelines.image' => 'php:%s-cli-alpine',
            'hub.pipelines.php_versions' => ['8.4'],
            'hub.pipelines.default_php' => '8.4',
        ]);
    }

    /**
     * @return list<string>
     */
    private function leftovers(int $run): array
    {
        $found = [];

        foreach ([['ps', '--all'], ['network', 'ls'], ['volume', 'ls']] as $list) {
            $process = new Process(['docker', ...$list, '--quiet', '--filter', 'label=hub.run='.$run]);
            $process->mustRun();
            array_push($found, ...array_filter(explode("\n", trim($process->getOutput()))));
        }

        return $found;
    }

    public function test_jobs_run_in_containers_with_their_service_and_leave_nothing_behind(): void
    {
        $this->project->secrets()->save(new Secret(['name' => 'API_TOKEN', 'value' => "first line\nsecond 'quoted' line"]));

        $run = $this->runPipeline(<<<'YAML'
            services: [redis]
            secrets: [API_TOKEN]
            env:
              GREETING: "it's \"quoted\" $HOME"
            stages:
              build:
                - run: 'php -r "echo PHP_MAJOR_VERSION.\".\".PHP_MINOR_VERSION.PHP_EOL;" && cat README.md && echo built > artifact.txt'
                - run: { name: Variables, command: 'echo "$GREETING" && echo "$HUB_STAGE $HUB_PHP $CI" && test "$(printf %s "$API_TOKEN" | wc -l)" = 1 && echo "$API_TOKEN"' }
                - run: { name: Redis, command: 'php -r "\$s = fsockopen(getenv(\"REDIS_HOST\"), (int) getenv(\"REDIS_PORT\")); fwrite(\$s, \"PING\r\n\"); echo fgets(\$s);"' }
                - run: { name: Confinement, command: 'grep CapEff /proc/self/status; test ! -e /var/run/docker.sock && echo "no docker socket"; hostname' }
              test:
                - run: { name: Artifact, command: 'cat artifact.txt && pwd' }
            YAML);

        $this->assertSame(PipelineStatus::Passed, $run->status, (string) $run->error.$this->logOf($run, PipelineRunner::SETUP));

        $setup = $this->logOf($run, PipelineRunner::SETUP);
        $this->assertStringContainsString('Starting redis', $setup);
        $this->assertStringContainsString('Container ready: php:8.4-cli-alpine, with redis', $setup);

        $this->assertSame("8.4\n# api\n", $this->logOf($run, 'run'));
        // The two lines of the secret arrived whole (wc counted its one line break) and came out as one mask.
        $this->assertSame("it's \"quoted\" \$HOME\nbuild 8.4 true\n••••••\n", $this->logOf($run, 'Variables'));
        $this->assertSame("+PONG\n", $this->logOf($run, 'Redis'));
        $this->assertStringContainsString("CapEff:\t0000000000000000\nno docker socket\n", $this->logOf($run, 'Confinement'));
        $this->assertSame("built\n/workspace\n", $this->logOf($run, 'Artifact'));

        $this->assertSame([], $this->leftovers($run->id));
    }

    public function test_a_step_that_takes_too_long_is_killed_in_its_container(): void
    {
        config(['hub.pipelines.step_timeout' => 2]);

        $run = $this->runPipeline("stages:\n  test:\n    - run: echo started; sleep 120; echo finished\n    - run: echo never\n");
        $steps = $run->jobs[0]->steps;

        $this->assertSame(PipelineStatus::Failed, $run->status);
        $this->assertSame(['passed', 'failed', 'skipped'], $steps->map(fn ($step) => $step->status->value)->all());
        $this->assertStringContainsString("started\nStopped: the step ran for more than", $steps[1]->log);
        $this->assertSame([], $this->leftovers($run->id));
    }

    public function test_a_failing_command_fails_the_step_with_its_exit_code(): void
    {
        $run = $this->runPipeline("stages:\n  test:\n    - run: |\n        echo one\n        false\n        echo two\n");
        $step = $run->jobs[0]->steps[1];

        $this->assertSame(PipelineStatus::Failed, $run->status);
        $this->assertSame(1, $step->exit_code);
        $this->assertSame("one\n", $step->log);
    }

    public function test_reports_and_artifacts_come_out_of_the_containers(): void
    {
        $run = $this->runPipeline(<<<'YAML'
            stages:
              test:
                - run:
                    name: Tests
                    command: |
                      mkdir -p coverage && echo report > coverage/index.html && echo hello > app.txt
                      printf '<testsuite><testcase name="breaks" file="/workspace/tests/A.php" line="3"><failure>Not so\n/workspace/tests/A.php:5</failure></testcase></testsuite>' > "$HUB_REPORTS/one.xml"
                      printf '<checkstyle><file name="app/B.php"><error line="7" severity="error" message="Wrong"/></file></checkstyle>' > "$HUB_REPORTS/two words.xml"
                      exit 1
            artifacts:
              app: app.txt
              coverage: [coverage/, nothing/]
            YAML);

        $this->assertSame(PipelineStatus::Failed, $run->status);
        $this->assertSame(['total' => 1, 'failed' => 1, 'skipped' => 0, 'seconds' => 0], $run->jobs[0]->steps[1]->tests);
        $this->assertSame([['tests/A.php', 5, 'Not so'], ['app/B.php', 7, 'Wrong']], $run->notes->map(fn ($note) => [$note->path, $note->line, $note->message])->all());
        $this->assertNull($run->warnings);
        $this->assertSame(['app.txt', 'coverage.tar.gz'], $run->artifacts->pluck('file')->all());
        $this->assertSame("hello\n", file_get_contents($run->artifacts[0]->location()));
        exec('tar -xzOf '.escapeshellarg($run->artifacts[1]->location()).' coverage/index.html', $contents);
        $this->assertSame(['report'], $contents);
        $this->assertSame([], $this->leftovers($run->id));

        // The caches of a project stay as long as the project does
        $cache = 'hub-cache-'.$this->project->id;
        PipelineRunner::executor()->prune([$this->project->id]);
        $this->assertTrue($this->hasVolume($cache));
        PipelineRunner::executor()->prune([]);
        $this->assertFalse($this->hasVolume($cache));
    }

    private function hasVolume(string $name): bool
    {
        return (new Process(['docker', 'volume', 'inspect', $name]))->run() === 0;
    }
}
