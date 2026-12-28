<?php

namespace Tests\Feature;

use App\Enums\ProjectRole;
use App\Models\AuditEvent;
use App\Models\DeployToken;
use App\Models\Project;
use App\Models\Repository;
use App\Models\User;
use App\Services\Git\GitRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class DeployTokenTest extends TestCase
{
    use RefreshDatabase;

    private Repository $repository;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $project = Project::factory()->create(['slug' => 'shop']);
        $this->owner = User::factory()->create();
        $project->addMember($this->owner, ProjectRole::Owner);
        $this->repository = $project->repositories()->create(['name' => 'api', 'slug' => 'api']);
        $other = $project->repositories()->create(['name' => 'web', 'slug' => 'web']);

        foreach ([$this->repository, $other] as $repository) {
            GitRepository::init($repository->storagePath())
                ->commitFile('main', null, 'README.md', "# {$repository->slug}\n", 'Initial commit', 'Ada', 'ada@example.test');
        }
    }

    private function refs(string $repository, string $service, string $token): TestResponse
    {
        return $this->get("/git/{$repository}.git/info/refs?service={$service}", ['Authorization' => 'Basic '.base64_encode('cipi:'.$token)]);
    }

    public function test_it_reads_its_repository_and_nothing_else(): void
    {
        [$token, $plain] = DeployToken::issue($this->repository, $this->owner, 'cipi:shop');

        $this->assertStringContainsString('refs/heads/main', $this->refs('shop/api', 'git-upload-pack', $plain)->assertOk()->streamedContent());
        $this->assertNotNull($token->refresh()->last_used_at);

        $this->refs('shop/api', 'git-receive-pack', $plain)->assertForbidden();
        $this->refs('shop/web', 'git-upload-pack', $plain)->assertNotFound();
        $this->refs('nope/api', 'git-upload-pack', $plain)->assertNotFound();
        $this->getJson('/api/v1/user', ['Authorization' => 'Bearer '.$plain])->assertUnauthorized();

        // It installs the packages the code needs, and publishes none
        $this->get('/composer/packages.json', ['Authorization' => 'Basic '.base64_encode('cipi:'.$plain)])->assertOk();
        $this->getJson('/npm/-/whoami', ['Authorization' => 'Bearer '.$plain])->assertOk()->assertExactJson(['username' => 'The deploy token "cipi:shop"']);
        $this->putJson('/npm/-/projects/shop/@acme%2fkit', [], ['Authorization' => 'Bearer '.$plain])->assertForbidden();

        // Unless it was made for the code alone
        [, $code] = DeployToken::issue($this->repository, $this->owner, 'code', packages: false);
        $this->refs('shop/api', 'git-upload-pack', $code)->assertOk();
        $this->get('/composer/packages.json', ['Authorization' => 'Basic '.base64_encode('cipi:'.$code)])->assertUnauthorized();
    }

    public function test_it_outlives_the_person_who_made_it_and_not_its_deletion(): void
    {
        [$token, $plain] = DeployToken::issue($this->repository, $this->owner, 'cipi:shop');

        $this->owner->delete();
        $this->refs('shop/api', 'git-upload-pack', $plain)->assertOk();
        $this->assertNull($token->refresh()->created_by);

        $token->delete();
        $this->refs('shop/api', 'git-upload-pack', $plain)->assertUnauthorized();
    }

    public function test_it_is_shown_once_and_only_its_hash_is_stored(): void
    {
        $page = '/projects/shop/api/integrations';

        $this->actingAs($this->owner)->post($page.'/deploy-tokens', ['name' => 'production'])->assertRedirect($page)->assertSessionHas('new_deploy_token');
        $plain = session('new_deploy_token');
        $token = DeployToken::sole();

        $this->assertStringStartsWith(DeployToken::PREFIX, $plain);
        $this->assertSame(hash('sha256', $plain), $token->token_hash);

        $this->get($page)->assertInertia(fn ($page) => $page->where('new_deploy_token', $plain)->where('deploy_tokens.0.name', 'production')->missing('deploy_tokens.0.token_hash'));
        $this->get($page)->assertInertia(fn ($page) => $page->where('new_deploy_token', null));

        $this->delete($page.'/deploy-tokens/'.$token->id)->assertRedirect($page);
        $this->assertSame(0, DeployToken::count());
    }

    public function test_the_security_log_has_who_made_it_and_what_it_read(): void
    {
        [$token, $plain] = DeployToken::issue($this->repository, $this->owner, 'cipi:shop');
        $fetch = fn () => $this->call('POST', '/git/shop/api.git/git-upload-pack', server: ['HTTP_AUTHORIZATION' => 'Basic '.base64_encode('cipi:'.$plain), 'CONTENT_TYPE' => 'application/x-git-upload-pack-request'], content: '0000');
        $fetch()->assertOk();
        $fetch()->assertOk();
        $this->actingAs($this->owner)->delete('/projects/shop/api/integrations/deploy-tokens/'.$token->id)->assertRedirect();

        $this->assertSame([
            ['deploy_token.created', $this->owner->name, 'cipi:shop'],
            ['code.fetched', 'Deploy token cipi:shop', null],
            ['deploy_token.revoked', $this->owner->name, 'cipi:shop'],
        ], AuditEvent::where('repository_id', $this->repository->id)->oldest('id')->get()->map(fn (AuditEvent $e) => [$e->action->value, $e->actor, $e->subject])->all());
    }
}
