<?php

namespace Tests\Feature;

use App\Enums\ProjectRole;
use App\Models\Project;
use App\Models\Repository;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class RepositoryTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['name' => 'Ada Owner', 'email' => 'ada@example.test']);
        $this->project = Project::factory()->create(['slug' => 'shop']);
        $this->project->addMember($this->owner, ProjectRole::Owner);
    }

    private function createRepository(bool $readme = true): Repository
    {
        $this->actingAs($this->owner)
            ->post('/projects/shop/repositories', ['name' => 'api', 'description' => 'Storefront API', 'readme' => $readme])
            ->assertRedirect('/projects/shop/api');

        return Repository::firstWhere('slug', 'api');
    }

    private function member(ProjectRole $role): User
    {
        $user = User::factory()->create();
        $this->project->addMember($user, $role);

        return $user;
    }

    public function test_a_new_repository_with_a_readme_can_be_browsed(): void
    {
        $repository = $this->createRepository();

        $this->assertFileExists($repository->storagePath().'/HEAD');

        $this->get('/projects/shop/api')->assertInertia(fn (Assert $page) => $page
            ->component('repositories/show')
            ->where('empty', false)
            ->where('revision', 'main')
            ->where('branches', ['main'])
            ->has('entries', 1)
            ->where('entries.0.name', 'README.md')
            ->where('entries.0.commit.subject', 'Initial commit')
            ->where('latest.author_name', 'Ada Owner')
            ->where('repository.clone_url', url('/git/shop/api.git')));
    }

    public function test_a_new_repository_without_a_readme_is_empty(): void
    {
        $this->createRepository(readme: false);

        $this->get('/projects/shop/api')->assertInertia(fn (Assert $page) => $page
            ->component('repositories/show')
            ->where('empty', true)
            ->has('entries', 0));
    }

    public function test_only_owners_and_maintainers_create_repositories(): void
    {
        $this->actingAs($this->member(ProjectRole::Developer))->post('/projects/shop/repositories', ['name' => 'api'])->assertForbidden();
        $this->actingAs($this->member(ProjectRole::Maintainer))->post('/projects/shop/repositories', ['name' => 'api'])->assertRedirect();
        $this->actingAs(User::factory()->create())->post('/projects/shop/repositories', ['name' => 'web'])->assertNotFound();
    }

    public function test_repository_names_are_validated(): void
    {
        $this->createRepository();

        foreach (['Bad Name!', 'api', 'settings', 'thing.git', '-leading'] as $name) {
            $this->actingAs($this->owner)->post('/projects/shop/repositories', ['name' => $name])->assertSessionHasErrors('slug');
        }

        $this->assertSame(1, Repository::count());
    }

    public function test_a_file_can_be_viewed(): void
    {
        $this->createRepository();

        $this->get('/projects/shop/api/blob/main/README.md')->assertInertia(fn (Assert $page) => $page
            ->component('repositories/blob')
            ->where('path', 'README.md')
            ->where('file.content', "# api\n\nStorefront API\n")
            ->where('file.binary', false)
            ->where('editable', true));
    }

    public function test_a_file_address_in_the_tree_view_leads_to_the_file(): void
    {
        $this->createRepository();

        $this->get('/projects/shop/api/tree/main/README.md')->assertRedirect('/projects/shop/api/blob/main/README.md');
    }

    public function test_unknown_paths_and_revisions_are_not_found(): void
    {
        $this->createRepository();

        $this->get('/projects/shop/api/blob/main/missing.php')->assertNotFound();
        $this->get('/projects/shop/api/tree/nope')->assertNotFound();
        $this->get('/projects/shop/api/blob/main/..%2F..%2Fetc%2Fpasswd')->assertNotFound();
        $this->get('/projects/shop/api/tree/main~1')->assertNotFound();
    }

    public function test_people_outside_the_project_cannot_read_code(): void
    {
        $this->createRepository();

        $this->actingAs(User::factory()->create());

        $this->get('/projects/shop/api')->assertNotFound();
        $this->get('/projects/shop/api/blob/main/README.md')->assertNotFound();
        $this->get('/projects/shop/api/archive/main.zip')->assertNotFound();
    }

    public function test_a_branch_downloads_as_a_zip(): void
    {
        $this->createRepository();

        $response = $this->get('/projects/shop/api/archive/main.zip')->assertOk();
        $zip = $response->streamedContent();

        $this->assertStringContainsString('api-main.zip', $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('PK', $zip);
        $this->assertStringContainsString('api-main/README.md', $zip);
    }

    public function test_the_editor_commits_to_a_new_branch(): void
    {
        $repository = $this->createRepository();
        $git = $repository->git();
        $base = $git->resolveCommit('main');

        $this->get('/projects/shop/api/edit/main/README.md')->assertInertia(fn (Assert $page) => $page
            ->component('repositories/edit')
            ->where('base', $base)
            ->where('content', "# api\n\nStorefront API\n"));

        $this->put('/projects/shop/api/edit/main/README.md', [
            'content' => "# api\n\nNow with refunds.\n",
            'message' => 'Describe refunds',
            'target' => 'new',
            'branch' => 'docs/refunds',
            'base' => $base,
        ])->assertRedirect('/projects/shop/api/blob/docs/refunds/README.md');

        $this->assertEqualsCanonicalizing(['main', 'docs/refunds'], $git->branches());
        $this->assertSame($base, $git->resolveCommit('main'));

        $commit = $git->resolveCommit('docs/refunds');

        $this->assertSame("# api\n\nNow with refunds.\n", $git->blob($commit, 'README.md')['content']);
        $this->assertSame('Describe refunds', $git->lastCommit($commit)['subject']);
        $this->assertSame('ada@example.test', $git->lastCommit($commit)['author_email']);

        // The new branch, with its slash, is browsable.
        $this->get('/projects/shop/api/tree/docs/refunds')->assertInertia(fn (Assert $page) => $page->where('revision', 'docs/refunds')->where('path', ''));
    }

    public function test_the_editor_keeps_whitespace_exactly(): void
    {
        $repository = $this->createRepository();
        $git = $repository->git();
        $content = "\n\n  indented  \n\ttab\n\n";

        $this->put('/projects/shop/api/edit/main/README.md', [
            'content' => $content,
            'message' => 'Whitespace',
            'target' => 'current',
            'base' => $git->resolveCommit('main'),
        ])->assertRedirect('/projects/shop/api/blob/main/README.md');

        $this->assertSame($content, $git->blob($git->resolveCommit('main'), 'README.md')['content']);
    }

    public function test_the_editor_refuses_to_overwrite_newer_commits(): void
    {
        $repository = $this->createRepository();
        $git = $repository->git();
        $base = $git->resolveCommit('main');
        $edit = fn (string $content) => $this->put('/projects/shop/api/edit/main/README.md', ['content' => $content, 'message' => 'Edit', 'target' => 'current', 'base' => $base]);

        $edit('first')->assertSessionHasNoErrors();
        $edit('second')->assertSessionHasErrors('content');

        $this->assertSame('first', $git->blob($git->resolveCommit('main'), 'README.md')['content']);
    }

    public function test_the_editor_rejects_bad_input(): void
    {
        $repository = $this->createRepository();
        $base = $repository->git()->resolveCommit('main');
        $put = fn (array $data) => $this->put('/projects/shop/api/edit/main/README.md', $data + ['content' => 'x', 'message' => 'Edit', 'target' => 'new', 'base' => $base]);

        $put(['branch' => 'bad name'])->assertSessionHasErrors('branch');
        $put(['branch' => 'main'])->assertSessionHasErrors('branch');
        $put(['branch' => ''])->assertSessionHasErrors('branch');
        $put(['target' => 'current', 'content' => "# api\n\nStorefront API\n"])->assertSessionHasErrors('content');
        $put(['target' => 'current', 'message' => ''])->assertSessionHasErrors('message');

        $this->assertSame(['main'], $repository->git()->branches());
    }

    public function test_reporters_can_read_but_not_edit(): void
    {
        $repository = $this->createRepository();

        $this->actingAs($this->member(ProjectRole::Reporter));

        $this->get('/projects/shop/api/blob/main/README.md')->assertInertia(fn (Assert $page) => $page->where('editable', false));
        $this->get('/projects/shop/api/edit/main/README.md')->assertForbidden();
        $this->put('/projects/shop/api/edit/main/README.md', [
            'content' => 'x', 'message' => 'Edit', 'target' => 'current', 'base' => $repository->git()->resolveCommit('main'),
        ])->assertForbidden();
    }
}
