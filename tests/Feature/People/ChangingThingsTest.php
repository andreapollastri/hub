<?php

namespace Tests\Feature\People;

use App\Enums\AuditAction;
use App\Enums\Ecosystem;
use App\Enums\PipelineStatus;
use App\Enums\ProjectRole;
use App\Enums\TokenAccess;
use App\Models\AccessToken;
use App\Models\AuditEvent;
use App\Models\FormerAddress;
use App\Models\Package;
use App\Models\PipelineRun;
use App\Models\Project;
use App\Models\Repository;
use App\Models\User;
use App\Services\Packages\Policy;
use App\Services\RepositoryCreator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Renaming, moving and deleting projects and repositories. */
class ChangingThingsTest extends TestCase
{
    use RefreshDatabase;

    private User $ada;

    private Project $shop;

    private Repository $api;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ada = User::factory()->create(['name' => 'Ada']);
        $this->shop = Project::factory()->create(['name' => 'Shop', 'slug' => 'shop']);
        $this->shop->addMember($this->ada, ProjectRole::Owner);
        $this->api = app(RepositoryCreator::class)->create($this->shop, $this->ada, ['name' => 'api', 'readme' => true]);
        $this->actingAs($this->ada)->withSession(['auth.password_confirmed_at' => time()]);
    }

    public function test_a_renamed_project_answers_at_its_old_address(): void
    {
        $this->put('/projects/shop/-/settings', ['name' => 'Store', 'slug' => 'store', 'stack' => 'symfony'])->assertRedirect('/projects/store/-/settings');
        $this->assertSame('shop → store', AuditEvent::firstWhere('action', AuditAction::ProjectChanged)->subject);

        $this->get('/projects/shop')->assertRedirect('/projects/store');
        $this->get('/projects/shop/api/tree/main?x=1')->assertRedirect('/projects/store/api/tree/main?x=1');
        $this->withBasicAuth('ada', $this->token())->get('/git/shop/api.git/info/refs?service=git-upload-pack')->assertOk();

        // The new name is not for strangers
        $this->actingAs(User::factory()->create())->get('/projects/shop')->assertNotFound();
        $this->get('/projects/store')->assertNotFound();
    }

    public function test_an_old_name_belongs_to_whoever_takes_it(): void
    {
        $this->put('/projects/shop/-/settings', ['slug' => 'store']);
        $this->post('/projects', ['name' => 'Shop', 'stack' => 'other'])->assertRedirect('/projects/shop');
        $this->get('/projects/shop')->assertOk()->assertInertia(fn (Assert $page) => $page->where('project.name', 'Shop'));
        $this->assertSame(0, FormerAddress::count());
        $this->put('/projects/shop/-/settings', ['slug' => 'store'])->assertSessionHasErrors('slug');
        $this->put('/projects/shop/-/settings', ['slug' => 'Not This'])->assertSessionHasErrors('slug');
    }

    public function test_a_repository_is_renamed_and_nothing_moves_on_disk(): void
    {
        $path = $this->api->storagePath();
        $this->put('/projects/shop/api/settings', ['name' => 'Backend', 'description' => 'The API', 'default_branch' => 'main'])->assertRedirect('/projects/shop/backend/settings');

        $api = $this->api->fresh();
        $this->assertSame(['backend', 'backend', 'The API', $path], [$api->slug, $api->name, $api->description, $api->storagePath()]);
        $this->get('/projects/shop/api/blob/main/README.md')->assertRedirect('/projects/shop/backend/blob/main/README.md');

        // Both names changed: the first address still finds it
        $this->put('/projects/shop/-/settings', ['slug' => 'store']);
        $this->get('/projects/shop/api')->assertRedirect('/projects/store/backend');
        $this->withBasicAuth('ada', $this->token())->get('/git/shop/api.git/info/refs?service=git-upload-pack')->assertOk();
        $this->withToken($this->token(TokenAccess::Api))->getJson('/api/v1/repositories/shop/api')->assertOk()->assertJsonPath('data.full_name', 'store/backend');
    }

    public function test_the_default_branch_changes_where_git_looks(): void
    {
        $git = $this->api->git();
        $git->commitFile('next', (string) $git->resolveCommit('main'), 'a.txt', 'a', 'Next', 'Ada', 'ada@example.com', newBranch: true);

        $this->put('/projects/shop/api/settings', ['default_branch' => 'nope'])->assertSessionHasErrors('default_branch');
        $this->put('/projects/shop/api/settings', ['default_branch' => 'next'])->assertSessionHasNoErrors();
        $this->assertSame(['next', 'next'], [$git->headBranch(), $this->api->fresh()->default_branch]);
    }

    public function test_maintainers_describe_and_owners_rename(): void
    {
        $sara = User::factory()->create();
        $this->shop->addMember($sara, ProjectRole::Maintainer);
        $this->actingAs($sara);

        $this->put('/projects/shop/api/settings', ['name' => 'api', 'description' => 'New'])->assertSessionHasNoErrors();
        $this->put('/projects/shop/api/settings', ['name' => 'other'])->assertForbidden();
        $this->delete('/projects/shop/api/settings', ['confirmation' => 'api'])->assertForbidden();
        $this->post('/projects/shop/api/settings/move', ['project' => 'x'])->assertForbidden();
        $this->shop->addMember($sara, ProjectRole::Developer);
        $this->get('/projects/shop/api/settings')->assertForbidden();
    }

    public function test_a_repository_moves_with_its_packages(): void
    {
        $blog = Project::factory()->create(['slug' => 'blog']);
        $this->package('acme/api');

        $this->post('/projects/shop/api/settings/move', ['project' => 'blog'])->assertSessionHasErrors('project');
        $blog->addMember($this->ada, ProjectRole::Maintainer);
        app(RepositoryCreator::class)->create($blog, $this->ada, ['name' => 'api']);
        $this->post('/projects/shop/api/settings/move', ['project' => 'blog'])->assertSessionHasErrors('project');
        $blog->repositories()->delete();

        PipelineRun::start($this->api, null, ['status' => PipelineStatus::Queued, 'trigger' => 'push', 'ref' => 'main', 'ref_type' => 'branch', 'commit_sha' => str_repeat('a', 40)]);
        $this->post('/projects/shop/api/settings/move', ['project' => 'blog'])->assertSessionHasErrors('project');
        PipelineRun::query()->delete();

        $this->post('/projects/shop/api/settings/move', ['project' => 'blog'])->assertRedirect('/projects/blog/api/settings');
        $this->assertSame($blog->id, Package::sole()->project_id);
        $this->get('/projects/shop/api')->assertRedirect('/projects/blog/api');
        $this->assertSame(2, AuditEvent::where('action', AuditAction::RepositoryMoved)->count());

        // Whoever was in the old project only does not follow it
        $sara = User::factory()->create();
        $this->shop->addMember($sara, ProjectRole::Developer);
        $this->actingAs($sara)->get('/projects/shop/api')->assertNotFound();
        $this->withBasicAuth('sara', $this->token(user: $sara))->get('/git/shop/api.git/info/refs?service=git-upload-pack')->assertNotFound();
    }

    public function test_a_repository_is_deleted_with_its_files(): void
    {
        $path = $this->api->storagePath();
        $this->package('acme/api');
        PipelineRun::start($this->api, null, ['status' => PipelineStatus::Queued, 'trigger' => 'push', 'ref' => 'main', 'ref_type' => 'branch', 'commit_sha' => str_repeat('a', 40)]);

        $this->delete('/projects/shop/api/settings', ['confirmation' => 'shop'])->assertSessionHasErrors('confirmation');
        $this->assertDirectoryExists($path);
        $this->delete('/projects/shop/api/settings', ['confirmation' => 'API'])->assertRedirect('/projects/shop');

        $this->assertDirectoryDoesNotExist($path);
        $this->assertSame([0, 0, 0], [Repository::count(), PipelineRun::count(), Package::count()]);
        // Nobody on Packagist can take the place of what is gone
        $this->assertTrue(Policy::current()->isReserved('acme/api'));

        // The log still says which one it was
        $line = AuditEvent::firstWhere('action', AuditAction::RepositoryDeleted);
        $this->assertSame([null, 'shop/api'], [$line->repository_id, $line->about]);
        $this->get('/projects/shop/-/audit')->assertInertia(fn (Assert $page) => $page->where('events.0.about', 'shop/api'));
    }

    public function test_a_project_is_deleted_with_everything_in_it(): void
    {
        $path = $this->api->storagePath();
        $this->package('acme/api');

        $this->delete('/projects/shop/-/settings', ['confirmation' => 'x'])->assertSessionHasErrors('confirmation');
        $this->delete('/projects/shop/-/settings', ['confirmation' => 'shop'])->assertRedirect('/projects');
        $this->assertDirectoryDoesNotExist($path);
        $this->assertSame([0, 0, 0], [Project::count(), Repository::count(), Package::count()]);
        $this->get('/projects/shop')->assertNotFound();
    }

    public function test_an_administrator_looks_after_a_project_without_reading_it(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        $this->actingAs($admin);

        $this->get('/projects/shop/api')->assertNotFound();
        $this->get('/projects/shop/-/settings')->assertOk()->assertInertia(fn (Assert $page) => $page->has('repositories', 1)->where('can.read', false));
        $this->get('/projects/shop/api/settings')->assertOk();
        $this->put('/projects/shop/api/settings', ['name' => 'backend'])->assertSessionHasNoErrors();
        $this->delete('/projects/shop/backend/settings', ['confirmation' => 'backend'])->assertRedirect('/projects/shop/-/settings');
    }

    private function package(string $name): void
    {
        $package = new Package(['ecosystem' => Ecosystem::Composer, 'name' => $name, 'kind' => Package::PRIVATE, 'status' => Package::ACTIVE]);
        $package->project_id = $this->shop->id;
        $package->repository_id = $this->api->id;
        $package->save();
    }

    private function token(TokenAccess $access = TokenAccess::Git, ?User $user = null): string
    {
        return AccessToken::issue($user ?? $this->ada, 'test', access: $access)[1];
    }
}
