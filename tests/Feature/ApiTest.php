<?php

namespace Tests\Feature;

use App\Enums\PipelineStatus;
use App\Enums\ProjectRole;
use App\Enums\TokenAccess;
use App\Models\AccessToken;
use App\Models\Project;
use App\Models\User;
use App\Models\Webhook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\WithPipelines;
use Tests\TestCase;

class ApiTest extends TestCase
{
    use RefreshDatabase, WithPipelines;

    private const REPOSITORY = '/api/v1/repositories/shop/api';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPipelines();
    }

    /** Sign the next requests in as a new member with this role, or as a stranger. */
    private function as(?ProjectRole $role): User
    {
        $user = $role === null ? User::factory()->create() : $this->member($role);
        $this->withToken(AccessToken::issue($user, 'test', null, TokenAccess::Api)[1]);

        return $user;
    }

    public function test_a_request_needs_a_token_that_opens_the_api(): void
    {
        $user = $this->member(ProjectRole::Owner);

        $this->get('/api/v1/user')->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer realm="Hub"');
        $this->withToken('hub_pat_unknown')->get('/api/v1/user')->assertUnauthorized();
        $this->withToken(AccessToken::issue($user, 'old', now()->subDay(), TokenAccess::Api)[1])->get('/api/v1/user')->assertUnauthorized();

        foreach ([TokenAccess::Read, TokenAccess::Git] as $access) {
            $this->withToken(AccessToken::issue($user, 'git', null, $access)[1])->get('/api/v1/user')->assertForbidden();
        }

        [$token, $plain] = AccessToken::issue($user, 'api', null, TokenAccess::Api);
        $this->withToken($plain)->get('/api/v1/user')->assertOk()->assertExactJson(['data' => ['name' => $user->name, 'email' => $user->email, 'pipelines' => true]]);
        $this->assertNotNull($token->fresh()->last_used_at);
    }

    public function test_a_session_of_the_browser_does_not_open_the_api(): void
    {
        $this->actingAs($this->member(ProjectRole::Owner))->get('/api/v1/user')->assertUnauthorized();
    }

    public function test_requests_are_limited_for_each_person(): void
    {
        config(['hub.api.per_minute' => 2]);

        $this->as(ProjectRole::Owner);
        $this->get('/api/v1/user')->assertOk();
        $this->get('/api/v1/user')->assertOk();
        $this->get('/api/v1/user')->assertTooManyRequests();

        $this->as(ProjectRole::Owner);
        $this->get('/api/v1/user')->assertOk();
    }

    public function test_a_project_of_others_looks_like_one_that_does_not_exist(): void
    {
        $this->as(null);

        foreach (['', '/branches', '/tags', '/commits', '/pipelines', '/pipelines/1', '/webhooks'] as $path) {
            $theirs = $this->get(self::REPOSITORY.$path)->assertNotFound();
            $nowhere = $this->get('/api/v1/repositories/nowhere/api'.$path)->assertNotFound();

            $this->assertSame($nowhere->getContent(), $theirs->getContent());
        }

        $this->get('/api/v1/projects/shop')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        $this->post('/api/v1/projects/shop/repositories', ['name' => 'web'])->assertNotFound();
        $this->get('/api/v1/projects')->assertOk()->assertJsonCount(0, 'data');
        $this->get('/api/v1/repositories')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_projects_are_listed_with_the_role_and_created(): void
    {
        $this->as(ProjectRole::Developer);

        $this->get('/api/v1/projects')->assertOk()
            ->assertJsonPath('data.0.slug', 'shop')
            ->assertJsonPath('data.0.role', 'developer')
            ->assertJsonPath('data.0.can', ['write' => true, 'manage' => false])
            ->assertJsonPath('data.0.repositories_count', 1);

        $this->postJson('/api/v1/projects', ['name' => 'Back office', 'stack' => 'laravel'])->assertCreated()
            ->assertJsonPath('data.slug', 'back-office')
            ->assertJsonPath('data.role', 'owner');

        $this->post('/api/v1/projects', ['name' => 'No stack'])->assertUnprocessable()->assertJsonValidationErrors('stack');
    }

    public function test_repositories_are_listed_the_last_pushed_first_and_in_pages(): void
    {
        $this->as(ProjectRole::Reporter);
        $this->project->repositories()->create(['name' => 'empty', 'slug' => 'empty']);
        $this->project->repositories()->create(['name' => 'fresh', 'slug' => 'fresh'])->forceFill(['pushed_at' => now()])->save();
        $this->repository->forceFill(['pushed_at' => now()->subDay()])->save();
        Project::factory()->create()->repositories()->create(['name' => 'private', 'slug' => 'private']);

        $this->get('/api/v1/repositories?per_page=2')->assertOk()
            ->assertJsonPath('data.*.full_name', ['shop/fresh', 'shop/api'])
            ->assertJsonPath('data.1.can', ['write' => false, 'manage' => false])
            ->assertJsonPath('data.1.clone_url', url('/git/shop/api.git'))
            ->assertJsonPath('data.1.html_url', url('/projects/shop/api'));
        $this->get('/api/v1/repositories?per_page=2&page=2')->assertJsonPath('data.*.full_name', ['shop/empty'])->assertJsonPath('links.next', null);
        $this->get('/api/v1/projects/shop/repositories')->assertJsonPath('data.*.name', ['api', 'empty', 'fresh']);
        $this->get('/api/v1/repositories?per_page=1000')->assertUnprocessable();
    }

    public function test_only_who_manages_a_project_creates_repositories(): void
    {
        $this->as(ProjectRole::Developer);
        $this->post('/api/v1/projects/shop/repositories', ['name' => 'web'])->assertForbidden();

        $this->as(ProjectRole::Maintainer);
        $this->postJson('/api/v1/projects/shop/repositories', ['name' => 'Web', 'description' => 'The site', 'readme' => true])->assertCreated()
            ->assertJsonPath('data.full_name', 'shop/web')
            ->assertJsonPath('data.default_branch', 'main');
        $this->assertSame(['main'], $this->project->repositories()->firstWhere('slug', 'web')->git()->branches());

        $this->postJson('/api/v1/projects/shop/repositories', ['name' => 'web'])->assertUnprocessable()->assertJsonValidationErrors('slug');
        $this->postJson('/api/v1/projects/shop/repositories', ['name' => ['web']])->assertUnprocessable();
    }

    public function test_branches_tags_and_commits(): void
    {
        $this->as(ProjectRole::Reporter);
        $first = $this->repository->git()->resolveCommit('main');
        $this->commit("# notes\n", 'Write the notes', 'feature/notes', 'NOTES.md');
        $second = $this->repository->git()->resolveCommit('feature/notes');
        exec('git -C '.escapeshellarg($this->repository->storagePath()).' -c user.name=Ada -c user.email=ada@example.test tag -a v1.0 -m "First release" '.$first, result_code: $code);
        $this->assertSame(0, $code);

        $branches = $this->get(self::REPOSITORY.'/branches')->assertOk()->json('data');
        $this->assertEqualsCanonicalizing([['main', true, $first], ['feature/notes', false, $second]], array_map(fn ($b) => [$b['name'], $b['default'], $b['sha']], $branches));
        $this->get(self::REPOSITORY.'/branches?per_page=1')->assertJsonCount(1, 'data')->assertJsonPath('links.next', url(self::REPOSITORY.'/branches?page=2'));

        // An annotated tag gives the commit it marks, not the object of the tag.
        $this->get(self::REPOSITORY.'/tags')->assertJsonPath('data.0.name', 'v1.0')->assertJsonPath('data.0.sha', $first)->assertJsonPath('data.0.subject', 'First release');

        $this->get(self::REPOSITORY.'/commits')->assertJsonPath('data.*.sha', [$first])->assertJsonPath('data.0.author.name', 'Ada');
        $this->get(self::REPOSITORY.'/commits?ref=feature/notes')->assertJsonPath('data.*.subject', ['Write the notes', 'Initial commit']);
        $this->get(self::REPOSITORY.'/commits?ref=feature/notes&per_page=1&page=2')->assertJsonPath('data.*.sha', [$first])->assertJsonPath('links.next', null);
        $this->get(self::REPOSITORY.'/commits?ref=v1.0')->assertJsonPath('data.*.sha', [$first]);
        $this->get(self::REPOSITORY.'/commits?ref=nothing')->assertNotFound();
        $this->get(self::REPOSITORY.'/commits?ref=--all')->assertNotFound();
    }

    public function test_an_empty_repository_has_empty_lists(): void
    {
        $this->as(ProjectRole::Maintainer);
        $this->postJson('/api/v1/projects/shop/repositories', ['name' => 'empty'])->assertCreated();

        foreach (['branches', 'tags', 'commits', 'pipelines', 'webhooks'] as $list) {
            $this->get('/api/v1/repositories/shop/empty/'.$list)->assertOk()->assertJsonCount(0, 'data');
        }
    }

    public function test_pipelines_are_started_read_and_repeated(): void
    {
        $user = $this->as(ProjectRole::Developer);
        $this->commit("stages:\n  test:\n    - run: echo hello from the step\n");

        $this->post(self::REPOSITORY.'/pipelines', ['branch' => 'main'])->assertCreated()
            ->assertJsonPath('data.number', 1)
            ->assertJsonPath('data.trigger', 'manual')
            ->assertJsonPath('data.started_by', $user->name)
            ->assertJsonPath('data.html_url', url('/projects/shop/api/pipelines/1'));

        $run = $this->get(self::REPOSITORY.'/pipelines/1')->assertOk()->assertJsonPath('data.status', 'passed')->json('data');
        $step = collect($run['jobs'][0]['steps'])->last();
        $this->assertSame('passed', $step['status']);

        $log = $this->get(self::REPOSITORY.'/pipelines/1/steps/'.$step['id'].'/log')->assertOk();
        $this->assertStringContainsString('hello from the step', $log->getContent());
        $this->assertStringStartsWith('text/plain', $log->headers->get('Content-Type'));

        $this->post(self::REPOSITORY.'/pipelines/1/rerun')->assertCreated()->assertJsonPath('data.number', 2)->assertJsonPath('data.trigger', 'rerun');
        $this->get(self::REPOSITORY.'/pipelines?ref=main')->assertJsonPath('data.*.number', [2, 1])->assertJsonMissingPath('data.0.jobs');
        $this->get(self::REPOSITORY.'/pipelines?ref=other')->assertJsonCount(0, 'data');
        $this->get(self::REPOSITORY.'/pipelines/9')->assertNotFound();
        $this->post(self::REPOSITORY.'/pipelines', ['branch' => 'nothing'])->assertUnprocessable();
    }

    public function test_a_queued_pipeline_is_canceled(): void
    {
        $this->as(ProjectRole::Developer);
        $this->repository->pipelineRuns()->make(['trigger' => 'push', 'ref' => 'main', 'ref_type' => 'branch', 'commit_sha' => str_repeat('a', 40), 'config' => [], 'status' => PipelineStatus::Queued])
            ->forceFill(['number' => 1])->save();

        $this->post(self::REPOSITORY.'/pipelines/1/cancel')->assertOk()->assertJsonPath('data.status', 'canceled');
    }

    public function test_reporters_read_pipelines_and_start_none(): void
    {
        $this->runPipeline("stages:\n  test:\n    - run: 'true'\n");
        $this->as(ProjectRole::Reporter);

        $this->get(self::REPOSITORY.'/pipelines/1')->assertOk();
        $this->post(self::REPOSITORY.'/pipelines', ['branch' => 'main'])->assertForbidden();
        $this->post(self::REPOSITORY.'/pipelines/1/rerun')->assertForbidden();
        $this->post(self::REPOSITORY.'/pipelines/1/cancel')->assertForbidden();
    }

    public function test_pipelines_that_are_off_say_so(): void
    {
        config(['hub.pipelines.enabled' => false]);
        $this->as(ProjectRole::Developer);

        $this->get('/api/v1/user')->assertJsonPath('data.pipelines', false);
        $this->post(self::REPOSITORY.'/pipelines', ['branch' => 'main'])->assertConflict()->assertJsonPath('message', 'Pipelines are not enabled on this server.');
    }

    public function test_webhooks_are_created_tested_and_deleted(): void
    {
        config(['hub.webhooks.allow_local' => true]);
        Http::fake(['ci.example.test/*' => Http::response('no', 418)]);
        $this->as(ProjectRole::Maintainer);

        $webhook = $this->postJson(self::REPOSITORY.'/webhooks', ['url' => 'https://ci.example.test/hook', 'secret' => 'a-long-enough-secret', 'branch' => 'main'])
            ->assertCreated()
            ->assertJsonMissingPath('data.secret')
            ->assertJsonPath('data.last_delivery', null)
            ->json('data');

        $this->assertSame('a-long-enough-secret', Webhook::sole()->secret);
        $this->assertStringNotContainsString('a-long-enough-secret', (string) Webhook::toBase()->value('secret'));

        $this->post(self::REPOSITORY.'/webhooks/'.$webhook['id'].'/ping')->assertOk()
            ->assertJsonPath('data.last_delivery.status', 418)
            ->assertJsonPath('data.last_delivery.error', 'It answered 418.');
        Http::assertSentCount(1);

        $this->get(self::REPOSITORY.'/webhooks')->assertJsonCount(1, 'data');
        $this->delete(self::REPOSITORY.'/webhooks/'.$webhook['id'])->assertNoContent();
        $this->delete(self::REPOSITORY.'/webhooks/'.$webhook['id'])->assertNotFound();
    }

    public function test_webhooks_are_checked_before_they_are_saved(): void
    {
        $this->as(ProjectRole::Developer);
        $this->get(self::REPOSITORY.'/webhooks')->assertForbidden();
        $this->post(self::REPOSITORY.'/webhooks', ['url' => 'https://ci.example.test', 'secret' => 'a-long-enough-secret'])->assertForbidden();

        $this->as(ProjectRole::Owner);
        $this->post(self::REPOSITORY.'/webhooks', ['url' => 'file:///etc/passwd', 'secret' => 'short'])->assertUnprocessable()->assertJsonValidationErrors(['url', 'secret']);

        foreach (range(1, Webhook::MAX_PER_REPOSITORY) as $n) {
            $this->post(self::REPOSITORY.'/webhooks', ['url' => 'https://ci.example.test/'.$n, 'secret' => 'a-long-enough-secret'])->assertCreated();
        }

        $this->post(self::REPOSITORY.'/webhooks', ['url' => 'https://ci.example.test/more', 'secret' => 'a-long-enough-secret'])->assertUnprocessable();
    }

    public function test_the_webhook_of_another_repository_is_out_of_reach(): void
    {
        $other = $this->project->repositories()->create(['name' => 'web', 'slug' => 'web']);
        $owner = $this->as(ProjectRole::Owner);
        $webhook = Webhook::register($other, $owner, ['url' => 'https://ci.example.test', 'secret' => 'a-long-enough-secret']);

        $this->delete(self::REPOSITORY.'/webhooks/'.$webhook->id)->assertNotFound();
        $this->post(self::REPOSITORY.'/webhooks/'.$webhook->id.'/ping')->assertNotFound();
    }
}
