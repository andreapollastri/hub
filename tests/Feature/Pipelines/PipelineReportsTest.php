<?php

namespace Tests\Feature\Pipelines;

use App\Enums\PipelineStatus;
use App\Enums\ProjectRole;
use App\Models\PipelineArtifact;
use App\Models\PipelineNote;
use App\Models\Secret;
use App\Models\User;
use App\Services\Pipelines\LogBuffer;
use App\Services\Pipelines\Reports;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\WithPipelines;
use Tests\TestCase;

/**
 * What a run leaves besides its logs: test results, remarks next to the
 * lines of the code, and files to download.
 */
class PipelineReportsTest extends TestCase
{
    use RefreshDatabase, WithPipelines;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPipelines();
    }

    public function test_the_results_of_the_tests_are_read_from_their_report(): void
    {
        // What PHPUnit and Pest write, each in its own way
        $reports = (new Reports('/workspace'))->files(['phpunit.xml' => <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <testsuites><testsuite name="Feature" tests="4" time="1.5">
              <testcase name="test_a_refund" file="/workspace/tests/Feature/RefundTest.php" line="12" class="Tests\Feature\RefundTest" classname="Tests.Feature.RefundTest" assertions="1" time="0.5"/>
              <testcase name="test_too_much" file="/workspace/tests/Feature/RefundTest.php" line="20" class="Tests\Feature\RefundTest" time="0.25">
                <failure type="PHPUnit\Framework\ExpectationFailedException">Tests\Feature\RefundTest::test_too_much
            Expected response status code [422] but received 201.

            /workspace/vendor/laravel/framework/src/TestResponse.php:100
            /workspace/app/Services/RefundService.php:31
            /workspace/tests/Feature/RefundTest.php:27</failure>
              </testcase>
              <testcase name="test_later" file="/workspace/tests/Feature/RefundTest.php" line="40" time="0"><skipped/></testcase>
            </testsuite></testsuites>
            XML, 'pest.xml' => <<<'XML'
            <testsuites><testsuite name="x"><testcase name="it refunds" file="tests/Feature/OrderTest.php::it refunds" class="Tests\Feature\OrderTest" time="0.1">
              <error type="Error">Error: Call to undefined method
            at app/Models/Order.php:9</error></testcase></testsuite></testsuites>
            XML]);

        $this->assertSame(['total' => 4, 'failed' => 2, 'skipped' => 1, 'seconds' => 0.85], $reports->tests);
        $this->assertSame([
            ['kind' => 'test', 'level' => 'error', 'title' => 'RefundTest › test_too_much', 'message' => 'Expected response status code [422] but received 201.', 'path' => 'tests/Feature/RefundTest.php', 'line' => 27],
            ['kind' => 'test', 'level' => 'error', 'title' => 'OrderTest › it refunds', 'message' => 'Error: Call to undefined method', 'path' => 'tests/Feature/OrderTest.php', 'line' => null],
        ], $reports->notes);
    }

    public function test_the_remarks_of_the_checks_are_read_from_reports_and_from_the_log(): void
    {
        $reports = (new Reports('/workspace'))->files(['phpstan.xml' => <<<'XML'
            <checkstyle><file name="app/Models/Order.php">
              <error line="12" column="1" severity="error" message="Method Order::total() should return int." /></file>
            </checkstyle>
            XML, 'pint.xml' => <<<'XML'
            <checkstyle><file name="/workspace/app/Models/Order.php">
              <error severity="warning" source="PHP-CS-Fixer.a" message="Found violation(s) of type: no_unused_imports"/>
              <error severity="warning" source="PHP-CS-Fixer.b" message="Found violation(s) of type: ordered_imports"/></file>
            </checkstyle>
            XML])->log("Checking\n::warning file=./resources/js/app.ts,line=3,title=no-console::Two%0Alines, 100%25\n::error::No file at all\n::error file=/etc/passwd,line=1::Outside\n");

        $this->assertNull($reports->tests);
        $this->assertSame([
            ['error', null, 'Method Order::total() should return int.', 'app/Models/Order.php', 12],
            ['warning', null, 'no_unused_imports, ordered_imports', 'app/Models/Order.php', null],
            ['warning', 'no-console', "Two\nlines, 100%", 'resources/js/app.ts', 3],
            ['error', null, 'No file at all', null, null],
            ['error', null, 'Outside', null, null],
        ], array_map(fn (array $note) => [$note['level'], $note['title'], $note['message'], $note['path'], $note['line']], $reports->notes));
    }

    public function test_what_checkpoint_finds_is_read_from_its_log(): void
    {
        $reports = (new Reports('/workspace'))->checkpoint(implode("\n", [
            '  PASS  Debug Mode', '        Off.',
            "  \e[31mFAIL\e[0m  Raw SQL", '        Raw queries with variables:', "        \e[90m⚑ app/Order.php:12 — DB::raw(\"id = \$id\")\e[39m \e[34m[0123456789ab]\e[39m",
            '  WARN  Dependencies', '        ⚑ acme/pdf 2.1.0: CVE-2027-1 [ba9876543210]', '  PASS  HTTPS', '        ⚑ not said by a check that failed [ba9876543210]',
        ]));

        $this->assertSame([
            ['error', 'Raw SQL', 'DB::raw("id = $id")', 'app/Order.php', 12],
            ['warning', 'Dependencies', 'acme/pdf 2.1.0: CVE-2027-1', null, null],
        ], array_map(fn (array $note) => [$note['level'], $note['title'], $note['message'], $note['path'], $note['line']], $reports->notes));
    }

    public function test_a_report_that_is_not_one_is_left_out(): void
    {
        $reports = (new Reports('/workspace'))->files([
            'broken.xml' => '<testsuites><testcase',
            'other.xml' => '<phpunit bootstrap="x"/>',
            'entities.xml' => '<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><checkstyle><file name="a"><error line="1" message="&e;"/></file></checkstyle>',
            'many.xml' => '<checkstyle><file name="a.php">'.implode('', array_map(fn (int $i) => '<error line="'.$i.'" message="m"/>', range(1, 500))).'</file></checkstyle>',
        ]);

        $this->assertNull($reports->tests);
        $this->assertCount(Reports::LIMIT, $reports->notes);
    }

    public function test_a_step_that_fails_leaves_its_notes_and_its_tests(): void
    {
        $this->project->secrets()->save(new Secret(['name' => 'STRIPE_KEY', 'value' => 'gateway-key-7f3a91c2e410fa36']));
        $run = $this->runPipeline(<<<'YAML'
            php: [8.3, 8.4]
            secrets: [STRIPE_KEY]
            stages:
              test:
                - run:
                    name: Tests
                    command: |
                      echo '<testsuite><testcase name="works" time="1"/><testcase name="breaks" file="tests/A.php" line="3"><failure>It broke with '$STRIPE_KEY'</failure></testcase></testsuite>' > "$HUB_REPORTS/tests.xml"
                      echo "::notice file=app/B.php,line=2::Look here"
                      exit 1
              later:
                - run: echo never
            YAML);

        $this->assertSame(PipelineStatus::Failed, $run->status);
        $this->assertSame(['total' => 2, 'failed' => 1, 'skipped' => 0, 'seconds' => 1], $run->jobs[0]->steps[1]->tests);
        // Once, though it failed on two versions of PHP; and without the secret
        $this->assertSame([['breaks', 'It broke with '.LogBuffer::MASK, 'tests/A.php', 3], [null, 'Look here', 'app/B.php', 2]],
            $run->notes->map(fn (PipelineNote $note) => [$note->title, $note->message, $note->path, $note->line])->all());

        $this->actingAs($this->member(ProjectRole::Reporter))->get('/projects/shop/api/pipelines/1')->assertInertia(fn ($page) => $page
            ->where('run.tests', ['total' => 4, 'failed' => 2, 'skipped' => 0, 'seconds' => 2])
            ->where('run.notes.0.step', 'Tests')->where('run.notes.0.line', 3)->has('run.notes', 2));
        $this->assertSame([], glob($this->pipelinesPath.'/workspaces/*'));
    }

    public function test_the_report_of_a_check_is_made_when_it_fails(): void
    {
        $this->commit("<?php\nif (in_array('--format=checkstyle', \$argv)) { echo '<checkstyle><file name=\"app/Order.php\"><error severity=\"warning\" message=\"Found violation(s) of type: ordered_imports\"/></file></checkstyle>'; }\nelse { echo \"FAIL 1 file\\n\"; }\nexit(1);\n", path: 'pint.php');
        $run = $this->runPipeline("stages:\n  quality:\n    - run: { name: Install, command: 'mkdir -p vendor/bin; printf \"#!/bin/sh\\nexec php pint.php \\\"\\\$@\\\"\\n\" > vendor/bin/pint; chmod +x vendor/bin/pint' }\n    - pint\n");

        $this->assertSame(PipelineStatus::Failed, $run->status);
        $this->assertSame("FAIL 1 file\n", $this->logOf($run, 'pint'));
        $this->assertSame([['app/Order.php', null, 'ordered_imports']], $run->notes->map(fn (PipelineNote $note) => [$note->path, $note->line, $note->message])->all());
    }

    public function test_artifacts_are_kept_downloaded_and_removed_after_their_days(): void
    {
        $run = $this->runPipeline(<<<'YAML'
            stages:
              build:
                - run: mkdir -p dist coverage && echo app > dist/app.txt && echo a > coverage/a.html && echo b > coverage/b.html
                - run: exit 1
            artifacts:
              app: dist/*.txt
              coverage: { paths: [coverage/, clover.xml], days: 3 }
              missing: nothing/here
            YAML);

        // Also of a run that failed
        $this->assertSame(PipelineStatus::Failed, $run->status);
        $this->assertSame(['The artifact missing was not kept: nothing matches nothing/here.'], $run->warnings);
        [$app, $coverage] = $run->artifacts;
        $this->assertSame(['app', 'app.txt', 4], [$app->name, $app->file, $app->size]);
        $this->assertSame('coverage.tar.gz', $coverage->file);
        $this->assertEqualsWithDelta(3 * 86400, now()->diffInSeconds($coverage->expires_at), 10);
        exec('tar -tzf '.escapeshellarg($coverage->location()), $files);
        $this->assertSame(['coverage/', 'coverage/a.html', 'coverage/b.html'], collect($files)->sort()->values()->all());

        $url = '/projects/shop/api/pipelines/1/artifacts/';
        $reader = $this->member(ProjectRole::Reporter);
        $answer = $this->actingAs($reader)->get($url.$app->id)->assertOk()->assertDownload('app.txt')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame("app\n", $answer->getFile()->getContent());
        $this->actingAs(User::factory()->create())->get($url.$app->id)->assertNotFound();

        $this->travel(4)->days();
        $this->artisan('hub:pipelines-prune')->assertSuccessful();
        $this->assertFileDoesNotExist($coverage->location());
        $this->assertFileExists($app->location());
        $this->actingAs($reader)->get($url.$coverage->id)->assertNotFound();

        // Nothing stays of a run that went away with its repository
        $run->delete();
        touch(dirname($app->location()), time() - 90000);
        PipelineArtifact::prune();
        $this->assertDirectoryDoesNotExist(dirname($app->location()));
    }

    public function test_a_run_leaves_no_more_than_its_share(): void
    {
        config(['hub.pipelines.artifact_mb' => 1]);

        $run = $this->runPipeline("stages:\n  build:\n    - run: head -c 2000000 /dev/zero > big && echo small > small\nartifacts:\n  big: big\n  small: small\n");

        $this->assertSame(PipelineStatus::Passed, $run->status);
        $this->assertSame(['The artifact big was not kept. It is larger than the 1 MB one run can leave.'], $run->warnings);
        $this->assertSame(['small'], $run->artifacts->pluck('name')->all());
        $this->assertCount(1, glob(PipelineArtifact::directory().'/'.$run->id.'/*'));
    }
}
