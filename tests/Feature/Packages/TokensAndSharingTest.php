<?php

namespace Tests\Feature\Packages;

use App\Enums\Ecosystem;
use App\Enums\PipelineStatus;
use App\Enums\ProjectRole;
use App\Enums\TokenAccess;
use App\Models\AccessToken;
use App\Models\DeployToken;
use App\Models\Package;
use App\Models\PipelineRun;
use App\Models\Project;
use App\Models\Repository;
use App\Models\User;
use App\Services\Git\GitRepository;
use App\Services\Git\PushRecorder;
use App\Services\Packages\Composer\ComposerPackages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Tests\Concerns\WithPackages;
use Tests\Concerns\WithPipelines;
use Tests\TestCase;

/**
 * Tokens that open one project, some packages or one run of a pipeline;
 * packages shared with another project; versions that wait for a pipeline.
 */
class TokensAndSharingTest extends TestCase
{
    use RefreshDatabase, WithPackages, WithPipelines;

    private User $owner;

    private Project $other;

    private Package $package;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPackages();
        $this->setUpPipelines();

        $this->owner = $this->member(ProjectRole::Owner);
        $this->other = Project::factory()->create(['slug' => 'blog', 'name' => 'Blog']);
        $this->other->addMember($this->owner, ProjectRole::Owner);
        $this->commit('{"name":"acme/sdk"}', path: 'composer.json');
        $this->tag('1.0.0');
        $this->package = app(ComposerPackages::class)->publish($this->repository, $this->owner);
    }

    private function tag(string $name): string
    {
        Process::path($this->repository->storagePath())->run(['git', 'tag', '-f', $name, 'main'])->throw();

        return (string) $this->repository->git()->resolveCommit('main');
    }

    private function pushTag(string $name): PipelineRun
    {
        $before = $this->repository->git()->refs();
        $this->tag($name);
        app(PushRecorder::class)->record($this->repository, $this->owner, $before);

        return $this->repository->pipelineRuns()->latest('id')->first();
    }

    private function repositoryIn(Project $project): Repository
    {
        $repository = $project->repositories()->create(['name' => 'web', 'slug' => 'web']);
        GitRepository::init($repository->storagePath())->commitFile('main', null, 'README.md', "# web\n", 'Initial commit', 'Ada', 'ada@example.test');

        return $repository;
    }

    /** @return list<string> */
    private function versions(string $token): array
    {
        return $this->listed($this->composerMetadata('acme/sdk', $this->with($token)), 'acme/sdk');
    }

    /** @return array<string, string> */
    private function with(string $token): array
    {
        return ['Authorization' => 'Basic '.base64_encode('x:'.$token)];
    }

    public function test_a_token_for_one_project_opens_nothing_else(): void
    {
        $this->owner->forceFill(['is_admin' => true])->save();
        $web = $this->repositoryIn($this->other);

        $this->actingAs($this->owner)->session(['auth.password_confirmed_at' => time()]);
        $this->post('/settings/tokens', ['name' => 'blog', 'access' => 'api', 'project' => $this->other->id])->assertSessionHasNoErrors();
        $plain = session('new_token');
        $this->assertSame($this->other->id, AccessToken::sole()->project_id);
        $this->app['auth']->forgetGuards();

        $this->withToken($plain)->getJson('/api/v1/user')->assertOk()->assertJsonPath('data.project', 'blog');
        $this->withToken($plain)->getJson('/api/v1/projects')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.slug', 'blog');
        $this->withToken($plain)->getJson('/api/v1/projects/shop')->assertNotFound();
        $this->withToken($plain)->getJson('/api/v1/projects/shop/repositories/api')->assertNotFound();
        $this->withToken($plain)->postJson('/api/v1/projects', ['name' => 'New', 'stack' => 'laravel'])->assertForbidden();
        $this->get('/git/blog/web.git/info/refs?service=git-receive-pack', $this->with($plain))->assertOk();
        $this->assertStringContainsString('for another project', $this->get('/git/shop/api.git/info/refs?service=git-upload-pack', $this->with($plain))->assertNotFound()->getContent());
        $this->composerMetadata('acme/sdk', $this->with($plain))->assertNotFound();

        // The person is not made smaller for good, and the token goes away with its project
        $this->assertSame(ProjectRole::Owner, $this->project->roleOf($this->owner->fresh()));
        $this->actingAs($this->owner->fresh())->post('/settings/tokens', ['name' => 'x', 'access' => 'git', 'project' => Project::factory()->create()->id])->assertSessionHasErrors('project');
        $web->delete();
        $this->other->delete();
        $this->assertSame(0, AccessToken::count());
    }

    public function test_a_token_for_packages_opens_no_code_and_only_the_names_it_has(): void
    {
        $this->onPackagist('monolog/monolog', [$this->release('monolog/monolog', '3.0.0')]);
        $this->onPackagist('acme/other', [$this->release('acme/other', '1.0.0')]);

        $this->actingAs($this->owner)->session(['auth.password_confirmed_at' => time()]);
        $this->post('/settings/tokens', ['name' => 'client', 'access' => 'packages', 'packages' => ['acme/sdk', 'monolog/*']])->assertSessionHasNoErrors();
        $plain = session('new_token');

        $this->assertSame(['1.0.0'], $this->versions($plain));
        $this->composerMetadata('monolog/monolog', $this->with($plain))->assertOk();
        $this->composerMetadata('acme/other', $this->with($plain))->assertNotFound();
        $this->assertStringContainsString('installs packages', $this->get('/git/shop/api.git/info/refs?service=git-upload-pack', $this->with($plain))->assertForbidden()->getContent());
        $this->putJson('/npm/-/projects/shop/@acme%2fkit', [], ['Authorization' => 'Bearer '.$plain])->assertForbidden();

        $this->get('/settings/tokens')->assertInertia(fn ($page) => $page->where('tokens.0.packages', ['acme/sdk', 'monolog/*'])->where('tokens.0.access', 'Packages only')->has('projects', 2));
        $this->post('/settings/tokens', ['name' => 'x', 'access' => 'packages', 'packages' => ['a b']])->assertSessionHasErrors('packages.0');
        // The names belong to that level: a token for Git does not pretend to have them
        $this->post('/settings/tokens', ['name' => 'y', 'access' => 'git', 'packages' => ['acme/sdk']]);
        $this->assertNull(AccessToken::where('name', 'y')->sole()->packages);
    }

    public function test_a_run_has_a_token_of_its_own_until_it_ends(): void
    {
        $run = $this->runPipeline(<<<'YAML'
            stages:
              test:
                - run:
                    name: Token
                    command: |
                      echo "token $HUB_TOKEN"
                      echo "$COMPOSER_AUTH"
                      cat "$npm_config_userconfig"
            YAML);
        $this->assertSame(PipelineStatus::Passed, $run->status, $this->logOf($run, 'Token'));
        $this->assertSame("token ••••••\n{\"http-basic\":{\"localhost\":{\"username\":\"pipeline\",\"password\":\"••••••\"}}}\n//localhost/npm/:_authToken=\${HUB_TOKEN}\n", $this->logOf($run, 'Token'));
        $this->assertNull($run->token_hash);

        // While it runs
        $run->forceFill(['status' => PipelineStatus::Running])->save();
        $token = $run->issueToken();
        $sibling = $this->repositoryIn($this->project);
        $this->rules(['reserved' => ['@acme/*']]);

        $this->assertSame(['1.0.0'], $this->versions($token));
        $this->get('/git/shop/'.$sibling->slug.'.git/info/refs?service=git-upload-pack', $this->with($token))->assertOk();
        $this->get('/git/shop/api.git/info/refs?service=git-receive-pack', $this->with($token))->assertForbidden();
        $this->repositoryIn($this->other);
        $this->get('/git/blog/web.git/info/refs?service=git-upload-pack', $this->with($token))->assertNotFound();
        $this->getJson('/api/v1/user', ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
        $this->publishNpm($token, '1.0.0')->assertCreated();
        $this->publishNpm($token, '1.0.1', 'blog')->assertNotFound();
        $this->assertSame('Pipeline #1 of shop/api', Package::named(Ecosystem::Npm, '@acme/kit')->events()->sole()->detail);

        // And not a moment longer
        $run->finish(PipelineStatus::Passed);
        $this->composerMetadata('acme/sdk', $this->with($token))->assertUnauthorized();
    }

    private function publishNpm(string $token, string $version, string $project = 'shop')
    {
        $manifest = ['name' => '@acme/kit', 'version' => $version];

        return $this->putJson('/npm/-/projects/'.$project.'/@acme%2fkit', [
            'name' => '@acme/kit', 'versions' => [$version => $manifest],
            '_attachments' => ['kit.tgz' => ['data' => base64_encode($this->tar(['package.json' => (string) json_encode($manifest)]))]],
        ], ['Authorization' => 'Bearer '.$token]);
    }

    public function test_a_package_is_shared_with_another_project(): void
    {
        $server = DeployToken::issue($this->repositoryIn($this->other), null, 'blog')[1];
        $writer = User::factory()->create();
        $this->other->addMember($writer, ProjectRole::Maintainer);
        $token = AccessToken::issue($writer, 'laptop')[1];
        $this->composerMetadata('acme/sdk', $this->with($server))->assertNotFound();
        $this->composerMetadata('acme/sdk', $this->with($token))->assertNotFound();

        $this->actingAs($writer)->post('/packages/'.$this->package->id.'/projects', ['project' => $this->other->id])->assertForbidden();
        $this->actingAs($this->owner)->post('/packages/'.$this->package->id.'/projects', ['project' => Project::factory()->create()->id])->assertSessionHasErrors('project');
        $this->post('/packages/'.$this->package->id.'/projects', ['project' => $this->other->id])->assertSessionHasNoErrors();

        $this->assertSame(['1.0.0'], $this->versions($server));
        $this->assertSame(['1.0.0'], $this->versions($token));
        $this->actingAs($writer)->get('/packages/composer/acme/sdk')->assertOk()
            ->assertInertia(fn ($page) => $page->where('package.shared_with.0.name', 'Blog')->where('projects', [])->where('can.manage', false));

        $this->actingAs($this->owner)->delete('/packages/'.$this->package->id.'/projects/'.$this->other->id)->assertRedirect();
        $this->composerMetadata('acme/sdk', $this->with($server))->assertNotFound();
    }

    public function test_a_tag_becomes_a_version_when_its_pipeline_has_passed(): void
    {
        $token = AccessToken::issue($this->owner, 'laptop')[1];
        $this->actingAs($this->member(ProjectRole::Developer))->post('/packages/'.$this->package->id.'/gate', ['gated' => true])->assertForbidden();
        $this->actingAs($this->owner)->post('/packages/'.$this->package->id.'/gate', ['gated' => true])->assertRedirect();
        $this->assertSame(['1.0.0'], $this->versions($token), 'What is out stays out.');

        // It fails, and nobody gets it
        $this->commit("stages:\n  test:\n    - run: exit 1\n");
        $this->pushTag('1.1.0');
        $commit = (string) $this->repository->git()->resolveCommit('main');
        $this->assertSame(['1.0.0'], $this->versions($token));
        $this->assertSame('1.0.0', $this->package->fresh()->latest_version);
        $this->assertSame("acme/sdk 1.1.0 is not out yet. Pipeline #1 did not pass.\n", $this->get("/composer/dist/acme/sdk/{$commit}/1.1.0.zip", $this->with($token))->assertForbidden()->getContent());
        $this->get('/packages/composer/acme/sdk?version=1.1.0')->assertInertia(fn ($page) => $page->where('versions.0.verdict', ['status' => 'held', 'code' => 'pipeline', 'reason' => 'Pipeline #1 did not pass.']));

        // The next one passes
        $this->commit("stages:\n  test:\n    - run: echo fine\n");
        $this->pushTag('1.1.1');
        $this->assertEqualsCanonicalizing(['1.1.1', '1.0.0'], $this->versions($token));

        // And the other is let out by hand
        $this->post('/packages/'.$this->package->id.'/versions', ['version' => '1.1.0', 'action' => 'release'])->assertRedirect();
        $this->assertCount(3, $this->versions($token));

        // A tag that moves is new code
        $this->commit("stages:\n  test:\n    - run: exit 2\n");
        $this->pushTag('1.1.1');
        $this->assertCount(2, $this->versions($token));

        $this->post('/packages/'.$this->package->id.'/gate', ['gated' => false]);
        $this->assertCount(3, $this->versions($token));
    }

    public function test_an_npm_package_can_be_left_to_the_pipelines(): void
    {
        $this->rules(['reserved' => ['@acme/*']]);
        $laptop = AccessToken::issue($this->owner, 'laptop', access: TokenAccess::Git)[1];
        $this->publishNpm($laptop, '1.0.0')->assertCreated();
        $this->actingAs($this->owner)->post('/packages/'.Package::named(Ecosystem::Npm, '@acme/kit')->id.'/gate', ['gated' => true])->assertRedirect();

        $this->assertStringContainsString('come from a pipeline', $this->publishNpm($laptop, '1.1.0')->assertForbidden()->json('error'));

        $run = PipelineRun::start($this->repository, null, ['trigger' => 'schedule', 'ref' => 'main', 'ref_type' => 'branch', 'commit_sha' => str_repeat('a', 40), 'status' => PipelineStatus::Running]);
        $this->publishNpm($run->issueToken(), '1.1.0')->assertCreated();
    }
}
