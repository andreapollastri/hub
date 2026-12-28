<?php

namespace Tests\Feature\Api;

use App\Enums\Ecosystem;
use App\Enums\ProjectRole;
use App\Jobs\SyncMirror;
use App\Models\BackupDestination;
use App\Models\BackupRun;
use App\Models\GitMirror;
use App\Models\Package;
use App\Models\Project;
use App\Models\Repository;
use App\Models\User;
use App\Services\Git\GitRepository;
use App\Services\Mirrors\Remote;
use App\Services\Mirrors\Remotes;
use App\Services\Packages\Policy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\Concerns\WithApi;
use Tests\Concerns\WithBranches;
use Tests\Concerns\WithPackages;
use Tests\TestCase;

class PackagesAndServerTest extends TestCase
{
    use RefreshDatabase, WithApi, WithBranches, WithPackages;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPackages();
        $this->setUpBranches();
        $this->admin = User::factory()->create(['name' => 'Admin']);
        $this->admin->forceFill(['is_admin' => true])->save();
    }

    /** What the root tool of a server would have written. */
    private function managed(array $state = []): void
    {
        $file = tempnam(sys_get_temp_dir(), 'hub-update-state');
        file_put_contents($file, json_encode($state + ['channel' => 'stable', 'version' => '1.0.0', 'nightly' => '04:23', 'auto' => true, 'current' => '1.0.0', 'latest' => '1.1.0', 'target' => '1.1.0', 'update_available' => true, 'checked_at' => '2026-12-28T04:23:00Z', 'status' => 'ok', 'log' => ['[04:23:00] Backup'], 'finished_at' => '2026-12-27T04:25:00Z']));
        config(['hub.server.admin' => __FILE__, 'hub.server.update_state' => $file]);
        Process::fake();
        $this->beforeApplicationDestroyed(fn () => @unlink($file));
    }

    public function test_a_repository_becomes_a_package_that_another_project_installs(): void
    {
        $this->commit('main', 'composer.json', json_encode(['name' => 'shop/api', 'description' => 'Orders']), 'A package');
        $this->api($this->developer, 'POST', 'packages', ['repository' => 'shop/api'])->assertForbidden();
        $this->api($this->maintainer, 'POST', 'packages', ['repository' => 'shop/nope'])->assertNotFound();
        $id = $this->api($this->maintainer, 'POST', 'packages', ['repository' => 'shop/api'])->assertCreated()->assertJsonPath('data.name', 'shop/api')->assertJsonPath('data.html_url', url('/packages/composer/shop/api'))->json('data.id');

        $this->api($this->reporter, 'GET', 'packages')->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'shop/api');
        $this->api($this->reporter, 'GET', 'packages/composer/shop/api')->assertOk()->assertJsonPath('data.source.repository_slug', 'api');
        $stranger = User::factory()->create();
        $this->api($stranger, 'GET', 'packages/composer/shop/api')->assertNotFound();

        $other = Project::factory()->create(['slug' => 'library']);
        $other->addMember($stranger, ProjectRole::Reporter);
        $this->api($this->maintainer, 'POST', "packages/$id/projects", ['project' => 'library'])->assertJsonValidationErrors('project');
        $other->addMember($this->maintainer, ProjectRole::Developer);
        $this->api($this->maintainer, 'POST', "packages/$id/projects", ['project' => 'library'])->assertOk();
        $this->api($stranger, 'GET', 'packages/composer/shop/api')->assertOk();
        $this->api($this->maintainer, 'DELETE', "packages/$id/projects/library")->assertNoContent();
        $this->api($stranger, 'GET', 'packages/composer/shop/api')->assertNotFound();

        $this->api($this->maintainer, 'PUT', "packages/$id", ['gated' => true])->assertOk();
        $this->assertTrue(Package::find($id)->gated);
        $this->api($this->maintainer, 'POST', "packages/$id/sync")->assertOk();
        $this->api($this->developer, 'DELETE', "packages/$id")->assertForbidden();
        $this->api($this->maintainer, 'DELETE', "packages/$id")->assertNoContent();
        $this->assertSame(0, Package::count());
    }

    public function test_the_mirror_is_for_administrators(): void
    {
        [, $headers] = $this->client();
        $this->onPackagist('acme/pdf', [$this->release('acme/pdf', '2.0.0'), $this->release('acme/pdf', '2.1.0', daysAgo: 1)]);
        $this->composerMetadata('acme/pdf', $headers)->assertOk();
        $id = Package::where('ecosystem', Ecosystem::Composer)->sole()->id;

        $this->api($this->developer, 'GET', 'packages?kind=mirrored&q=pdf')->assertJsonPath('data.0.id', $id);
        $this->api($this->developer, 'GET', 'packages/composer/acme/pdf')->assertOk()->assertJsonPath('data.versions_known', 2);
        $this->api($this->admin, 'PUT', "packages/$id", ['cooldown_days' => 10])->assertForbidden()->assertJsonPath('message', 'This is for administrators.');
        $this->fullApi($this->admin, 'PUT', "packages/$id", ['cooldown_days' => 10000, 'status' => 'blocked'])->assertJsonValidationErrors('cooldown_days');
        $this->assertSame('active', Package::find($id)->status, 'Nothing is done when something is wrong');
        $this->fullApi($this->admin, 'PUT', "packages/$id", ['cooldown_days' => 10])->assertOk();
        $this->assertSame(10, Package::find($id)->cooldown_days);
        $this->fullApi($this->admin, 'PUT', "packages/$id", ['cooldown_days' => null, 'status' => 'blocked'])->assertJsonPath('data.status', 'blocked');
        $this->assertNull(Package::find($id)->cooldown_days);
        $this->fullApi($this->admin, 'POST', "packages/$id/versions", ['version' => '2.1.0', 'action' => 'approve', 'note' => 'Read it'])->assertOk();

        $this->api($this->developer, 'GET', 'package-rules')->assertJsonPath('data.cooldown_days', 3);
        $this->fullApi($this->developer, 'PUT', 'package-rules', ['cooldown_days' => 0])->assertForbidden();
        $this->fullApi($this->admin, 'PUT', 'package-rules', ['cooldown_days' => 5, 'direct' => ['big/*']])->assertOk()->assertJsonPath('data.cooldown_days', 5)->assertJsonPath('data.direct', ['big/*'])->assertJsonPath('data.new_packages', 'allow');
        $this->fullApi($this->admin, 'PUT', 'package-rules', ['direct' => ['not a name']])->assertJsonValidationErrors('direct.0');
        $this->assertSame(['big/*'], Policy::current()->direct);
    }

    public function test_the_copy_on_github_and_its_token_that_never_comes_out(): void
    {
        Bus::fake([SyncMirror::class]);
        // Another directory stands for GitHub
        $there = GitRepository::init(storage_path('framework/testing/github-'.uniqid().'.git'));
        $this->app->instance(Remotes::class, new class($there->path) extends Remotes
        {
            public function __construct(private readonly string $path) {}

            public function open(Repository $repository, GitMirror $mirror): Remote
            {
                return new Remote($repository->git()->path, $this->path, [], 'file');
            }
        });
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($there->path));

        $this->api($this->maintainer, 'GET', 'repositories/shop/api/mirror')->assertNotFound();
        $this->api($this->developer, 'PUT', 'repositories/shop/api/mirror', ['url' => 'https://github.com/acme/api', 'token' => 'github_pat_1'])->assertForbidden();
        $this->api($this->maintainer, 'PUT', 'repositories/shop/api/mirror', ['url' => 'ftp://github.com/acme/api', 'token' => 'x'])->assertJsonValidationErrors('url');
        $this->api($this->maintainer, 'PUT', 'repositories/shop/api/mirror', ['url' => 'https://github.com/acme/api', 'token' => 'github_pat_1', 'tags' => false])->assertOk()->assertDontSee('github_pat_1');
        $this->api($this->maintainer, 'PUT', 'repositories/shop/api/mirror', ['branches' => ['main']])->assertOk()->assertJsonPath('data.branches', ['main']);
        $this->api($this->maintainer, 'PUT', 'repositories/shop/api/mirror', ['url' => 'https://github.com/acme/api'])->assertJsonPath('data.branches', ['main'])->assertJsonPath('data.tags', false);
        $this->api($this->maintainer, 'PUT', 'repositories/shop/api/mirror', ['branches' => null])->assertJsonPath('data.branches', null);
        $this->api($this->maintainer, 'PUT', 'repositories/shop/api/mirror', ['url' => 'https://github.com/acme/other'])->assertJsonValidationErrors('token');
        $this->api($this->maintainer, 'POST', 'repositories/shop/api/mirror/sync')->assertStatus(202);
        Bus::assertDispatched(SyncMirror::class);
        $this->api($this->maintainer, 'DELETE', 'repositories/shop/api/mirror')->assertNoContent();
        $this->assertSame(0, GitMirror::count());
    }

    public function test_a_monitor_reads_the_updates_and_the_backups(): void
    {
        config(['hub.server.admin' => '/nowhere/hub-admin', 'hub.server.update_state' => '/nowhere/update.json']);
        $this->fullApi($this->admin, 'GET', 'server')->assertOk()->assertJsonPath('data.version', trim(file_get_contents(base_path('VERSION'))))->assertJsonPath('data.updates.managed', false)->assertJsonPath('data.backups.destinations', []);
        $this->fullApi($this->admin, 'POST', 'server/updates')->assertNotFound();
        $this->fullApi($this->admin, 'POST', 'server/backups')->assertJsonValidationErrors('backups');

        $this->managed();
        $destination = BackupDestination::create(['name' => 'Bucket', 'driver' => 's3', 'enabled' => true, 'config' => []]);
        $answer = $this->fullApi($this->admin, 'GET', 'server')->assertJsonPath('data.updates.available', '1.1.0')->assertJsonPath('data.updates.checked_at', '2026-12-28T04:23:00Z')->assertJsonPath('data.backups.destinations.0.name', 'Bucket');
        $this->assertArrayNotHasKey('log', $answer->json('data.updates.last'));

        $this->fullApi($this->admin, 'PUT', 'server/updates', ['channel' => 'nightly'])->assertJsonValidationErrors('channel');
        $this->fullApi($this->admin, 'PUT', 'server/updates', ['channel' => 'beta', 'automatic' => false])->assertOk();
        $this->fullApi($this->admin, 'POST', 'server/updates/check')->assertOk();
        $this->fullApi($this->admin, 'POST', 'server/updates', ['force' => true])->assertStatus(202);
        Process::assertRan(fn ($process) => $process->command === ['sudo', '-n', __FILE__, 'update', 'start', '--force']);

        $this->fullApi($this->admin, 'POST', 'server/backups', ['destination' => $destination->id])->assertStatus(202)->assertJsonPath('data.0.status', 'queued')->assertJsonPath('data.0.destination', 'Bucket');
        Process::assertRan(fn ($process) => $process->command === ['sudo', '-n', __FILE__, 'backup', 'start']);
        $this->fullApi($this->admin, 'GET', 'server/backups')->assertJsonCount(1, 'data');
        $this->assertSame($this->admin->id, BackupRun::sole()->user_id);
    }
}
