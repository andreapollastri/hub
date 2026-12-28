<?php

namespace Tests\Feature\Deployments;

use App\Enums\DeploymentStatus;
use App\Models\Deployment;
use App\Models\Preview;
use App\Models\PullRequest;
use App\Services\PullRequests\PullRequests;
use App\Services\RepositoryEditor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\WithServers;
use Tests\TestCase;

class PreviewsTest extends TestCase
{
    use RefreshDatabase, WithServers;

    private PullRequest $pull;

    private string $head;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpServers();
        $this->deploySection("preview:\n  on: pull_request\n  target: cipi://prod-01/shop\n  health: /up\n  env: { APP_ENV: preview }\n  database: empty\n");
        $this->head = $this->commit('feature', 'a.php', "<?php\n", 'Something new');
        $this->pull = app(PullRequests::class)->open($this->repository, $this->developer, ['title' => 'New', 'source' => 'feature', 'target' => 'main']);
    }

    public function test_a_pull_request_has_an_application_until_it_closes(): void
    {
        $this->pipeline($this->head, 'feature');
        $this->work();

        $deployment = $this->last();
        $this->assertSame([DeploymentStatus::Succeeded, null, 'https://shop-hub-pull-1.example.com'], [$deployment->status, $deployment->error, $deployment->url]);
        $this->assertSame(['pipeline', 'scan', 'prepare', 'create', 'env', 'deploy', 'health'], array_column($deployment->steps, 'key'));
        $preview = Preview::sole();
        $this->assertSame([$this->head, ['APP_ENV' => 'preview'], 'shop'], [$this->cipi->live($preview->app), $this->cipi->apps[$preview->app]['env'], $this->cipi->apps[$preview->app]['preview_of']]);
        $this->assertSame([$this->head, null], [$preview->live_commit, $this->environment('preview')->live_commit]);
        // The application it is made from stays as it was
        $this->assertSame(['main', []], [$this->cipi->apps['shop']['branch'], $this->cipi->apps['shop']['runs']]);

        // Another push goes to the same application
        $next = $this->commit('feature', 'b.php', "<?php\n", 'More');
        $this->pipeline($next, 'feature');
        $this->work();
        $this->assertSame([$next, 1], [$this->cipi->live($preview->app), Preview::count()]);

        app(PullRequests::class)->close($this->pull->fresh(), $this->developer);
        $this->cipi->pace = 0;
        $this->assertContains('DELETE /previews/'.$preview->app, $this->cipi->asked);
        $this->assertSame(0, Preview::count());
        $this->assertNull($this->repository->git()->branchCommit('hub/pull-1'));
    }

    public function test_the_pipeline_may_have_passed_before_it_was_opened(): void
    {
        app(PullRequests::class)->close($this->pull, $this->developer);
        $this->pipeline($this->head, 'feature');
        $this->assertSame(0, Deployment::count());

        app(PullRequests::class)->reopen($this->pull->fresh(), $this->developer);
        $this->assertSame([1, $this->pull->id], [Deployment::count(), $this->last()->pull_request_id]);
    }

    public function test_what_waits_is_canceled_with_it(): void
    {
        $this->pipeline($this->head, 'feature');
        app(PullRequests::class)->close($this->pull->fresh(), $this->developer);

        $this->assertSame([DeploymentStatus::Canceled, 'The pull request is closed.'], [$this->last()->status, $this->last()->error]);
    }

    public function test_one_that_a_server_does_not_remove_is_said(): void
    {
        $this->pipeline($this->head, 'feature');
        $this->work();
        $this->cipi->refuses = 422;
        app(PullRequests::class)->close($this->pull->fresh(), $this->developer);
        $this->assertSame('Service Unavailable', Preview::sole()->error);

        // Tried again later, by itself
        $this->cipi->refuses = null;
        $this->artisan('hub:deployments');
        $this->assertSame(1, Preview::count());
        $this->travel(7)->hours();
        $this->artisan('hub:deployments');
        $this->assertSame(0, Preview::count());
    }

    public function test_a_repository_that_goes_takes_them_with_it(): void
    {
        $this->pipeline($this->head, 'feature');
        $this->work();
        $app = Preview::sole()->app;
        app(RepositoryEditor::class)->delete($this->repository, 'api', $this->owner);

        $this->assertSame([0, 0], [Preview::count(), Deployment::count()]);
        $this->assertContains('DELETE /previews/'.$app, $this->cipi->asked);
    }
}
