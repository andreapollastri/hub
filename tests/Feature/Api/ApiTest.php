<?php

namespace Tests\Feature\Api;

use App\Enums\PipelineStatus;
use App\Enums\ProjectRole;
use App\Enums\TokenAccess;
use App\Models\AccessToken;
use App\Models\DeployToken;
use App\Models\PipelineRun;
use App\Models\Project;
use App\Models\Repository;
use App\Models\User;
use App\Models\Webhook;
use App\Services\Git\GitRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * What the clients that exist read: Cipi and its panel. New fields may come,
 * these must stay as they are.
 */
class ApiTest extends TestCase
{
    use RefreshDatabase;

    private Repository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $project = Project::factory()->create(['slug' => 'shop', 'name' => 'Shop']);
        $this->repository = $project->repositories()->create(['name' => 'api', 'slug' => 'api', 'description' => 'The API']);

        GitRepository::init($this->repository->storagePath())
            ->commitFile('main', null, 'README.md', "# api\n", 'Initial commit', 'Ada', 'ada@example.test');
    }

    private function as(?ProjectRole $role, TokenAccess $access = TokenAccess::Api): static
    {
        $user = User::factory()->create(['name' => 'Sara', 'email' => fake()->unique()->safeEmail()]);

        if ($role !== null) {
            $this->repository->project->addMember($user, $role);
        }

        return $this->withToken(AccessToken::issue($user, 'cipi', null, $access)[1]);
    }

    public function test_a_token_is_needed_and_must_be_made_for_the_api(): void
    {
        $this->getJson('/api/v1/user')->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer realm="Hub"');
        $this->withToken('hub_pat_not-a-real-token')->getJson('/api/v1/user')->assertUnauthorized();

        foreach ([TokenAccess::Read, TokenAccess::Git] as $access) {
            $this->as(ProjectRole::Owner, $access)->getJson('/api/v1/user')->assertForbidden()->assertJsonPath('message', 'This token opens Git and packages only. Create one for "Git and API" at '.route('tokens.index'));
        }

        // Without one, what exists and what does not answer the same, as JSON even when nobody asked for it.
        $this->flushHeaders();
        $this->get('/api/v1/repositories/shop/api')->assertUnauthorized()->assertHeader('Content-Type', 'application/json');
        $this->get('/api/v1/repositories/shop/nope')->assertUnauthorized();
    }

    public function test_a_session_of_the_browser_does_not_open_the_api(): void
    {
        $this->actingAs(User::factory()->create())->getJson('/api/v1/user')->assertUnauthorized();
    }

    public function test_the_account_and_its_projects(): void
    {
        $this->as(ProjectRole::Maintainer);

        $this->getJson('/api/v1/user')->assertOk()->assertJsonPath('data.name', 'Sara');
        $this->getJson('/api/v1/projects')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', 'shop')->assertJsonPath('data.0.role', 'maintainer')->assertJsonPath('data.0.repositories_count', 1);
        $this->assertNotNull(AccessToken::sole()->last_used_at);
    }

    public function test_the_repositories_are_the_ones_of_your_projects(): void
    {
        Project::factory()->create(['slug' => 'other'])->repositories()->create(['name' => 'hidden', 'slug' => 'hidden']);

        $this->as(ProjectRole::Reporter)->getJson('/api/v1/repositories')->assertOk()->assertJsonCount(1, 'data')->assertJson(['data' => [[
            'full_name' => 'shop/api', 'project' => 'shop', 'name' => 'api', 'description' => 'The API', 'default_branch' => 'main', 'pushed_at' => null,
            'clone_url' => url('/git/shop/api.git'), 'html_url' => url('/projects/shop/api'), 'role' => 'reporter', 'can' => ['write' => false, 'manage' => false],
        ]]]);

        $commit = $this->repository->git()->resolveCommit('main');
        $this->getJson('/api/v1/repositories/shop/api')->assertOk()->assertJsonPath('data.full_name', 'shop/api');
        $this->getJson('/api/v1/repositories/shop/api/branches')->assertOk()->assertJsonCount(1, 'data')->assertJson(['data' => [['name' => 'main', 'commit' => $commit, 'default' => true]]]);
    }

    public function test_what_is_not_yours_answers_as_what_does_not_exist(): void
    {
        $this->as(null);

        $this->assertSame(
            $this->getJson('/api/v1/repositories/shop/api')->assertNotFound()->json(),
            $this->getJson('/api/v1/repositories/shop/nope')->assertNotFound()->json(),
        );
        $this->postJson('/api/v1/repositories/shop/api/webhooks', [])->assertNotFound();
        $this->postJson('/api/v1/repositories/shop/api/deploy-tokens', [])->assertNotFound();
    }

    public function test_the_pipelines_of_a_repository(): void
    {
        $commit = (string) $this->repository->git()->resolveCommit('main');
        PipelineRun::start($this->repository, null, ['status' => PipelineStatus::Passed, 'trigger' => 'push', 'ref' => 'main', 'ref_type' => 'branch', 'commit_sha' => $commit, 'commit_subject' => 'Initial commit']);

        $this->as(ProjectRole::Reporter)->getJson('/api/v1/repositories/shop/api/pipelines')->assertOk()
            ->assertJsonPath('data.0.number', 1)->assertJsonPath('data.0.status', 'passed')->assertJsonPath('data.0.commit', $commit)
            ->assertJsonPath('data.0.html_url', url('/projects/shop/api/pipelines/1'));
    }

    public function test_deploy_tokens_are_made_listed_and_deleted(): void
    {
        $path = '/api/v1/repositories/shop/api/deploy-tokens';

        $created = $this->as(ProjectRole::Maintainer)->postJson($path, ['name' => 'cipi:shop'])->assertCreated()->json('data');
        $this->assertSame(DeployToken::sole()->id, DeployToken::findUsable($created['token'])?->id);

        $this->getJson($path)->assertOk()->assertJsonPath('data.0.name', 'cipi:shop')->assertJsonPath('data.0.created_by', 'Sara')
            ->assertJsonMissingPath('data.0.token')->assertJsonMissingPath('data.0.token_hash');
        $this->postJson($path, [])->assertUnprocessable()->assertJsonValidationErrors('name');

        $this->deleteJson($path.'/'.$created['id'])->assertNoContent();
        $this->deleteJson($path.'/'.$created['id'])->assertNotFound();
        $this->assertSame(0, DeployToken::count());
    }

    public function test_webhooks_are_made_listed_called_and_deleted(): void
    {
        $path = '/api/v1/repositories/shop/api/webhooks';
        $hook = ['url' => 'https://93.184.215.14/shop', 'secret' => 'a-secret-long-enough'];
        Http::fake(['*' => Http::response('', 202)]);

        $id = $this->as(ProjectRole::Owner)->postJson($path, $hook)->assertCreated()->assertJsonMissingPath('data.secret')->json('data.id');
        $this->postJson($path, $hook)->assertUnprocessable()->assertJsonValidationErrors(['url' => 'This repository already calls this address.']);
        $this->getJson($path)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.url', $hook['url'])->assertJsonPath('data.0.delivered', null)->assertJsonMissingPath('data.0.secret');

        $this->postJson($path.'/'.$id.'/ping')->assertOk()->assertJsonPath('data.delivered', true)->assertJsonPath('data.status', 202);

        $this->deleteJson($path.'/'.$id)->assertNoContent();
        $this->assertSame(0, Webhook::count());
    }

    public function test_developers_and_reporters_do_not_reach_tokens_and_webhooks(): void
    {
        $webhook = $this->repository->webhooks()->create(['url' => 'https://93.184.215.14/shop', 'secret' => 'a-secret-long-enough']);

        foreach ([ProjectRole::Developer, ProjectRole::Reporter] as $role) {
            $this->as($role);

            foreach (['deploy-tokens', 'webhooks'] as $what) {
                $this->getJson('/api/v1/repositories/shop/api/'.$what)->assertForbidden();
                $this->postJson('/api/v1/repositories/shop/api/'.$what, [])->assertForbidden();
            }

            $this->postJson('/api/v1/repositories/shop/api/webhooks/'.$webhook->id.'/ping')->assertForbidden();
            $this->deleteJson('/api/v1/repositories/shop/api/webhooks/'.$webhook->id)->assertForbidden();
        }

        $this->assertSame(1, Webhook::count());
    }

    public function test_requests_are_limited(): void
    {
        $this->as(ProjectRole::Reporter);

        $this->getJson('/api/v1/user')->assertOk()->assertHeader('X-RateLimit-Limit', '300');
    }
}
