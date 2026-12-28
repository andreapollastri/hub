<?php

namespace Tests\Feature\Backups;

use App\Enums\AuditAction;
use App\Enums\ProjectRole;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AuditEvent;
use App\Models\BackupDestination;
use App\Models\BackupRun;
use App\Models\Project;
use App\Models\Repository;
use App\Models\User;
use App\Services\Backups\BackupSettings;
use App\Services\Backups\RecoverySheet;
use App\Services\Backups\Worker;
use App\Services\Git\GitRepository;
use Illuminate\Support\Facades\Process;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\WithBackups;
use Tests\TestCase;

class BackupPagesTest extends TestCase
{
    use WithBackups;

    private const S3 = [
        'name' => 'Backblaze', 'driver' => 's3', 'endpoint' => 'https://s3.example.com/', 'region' => 'eu-central-1', 'bucket' => 'backups',
        'path' => '/hub/', 'key' => 'AKIA', 'secret' => 'very-secret',
    ];

    private const SFTP = [
        'name' => 'NAS', 'driver' => 'sftp', 'host' => 'nas.example.com', 'port' => 2222, 'username' => 'hub', 'auth' => 'password', 'password' => 'open sesame', 'path' => 'backups/hub/',
    ];

    private User $admin;

    private Project $shop;

    private Repository $api;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBackups();
        config(['hub.server.admin' => __FILE__]);
        Process::fake();
        Process::preventStrayProcesses();

        $this->admin = User::factory()->create();
        $this->admin->forceFill(['is_admin' => true])->save();
        $this->shop = Project::factory()->create(['slug' => 'shop', 'name' => 'Shop']);
        $this->shop->addMember($this->admin, ProjectRole::Owner);
        $this->api = $this->shop->repositories()->create(['name' => 'API', 'slug' => 'api', 'default_branch' => 'main']);
        GitRepository::init($this->api->storagePath())->commitFile('main', null, 'README.md', "# api\n", 'First', 'Ada', 'ada@example.test');
        $this->withSession(['auth.password_confirmed_at' => time()]);
    }

    protected function tearDown(): void
    {
        $this->tearDownBackups();

        parent::tearDown();
    }

    private function assertWoken(int $times = 1): void
    {
        Process::assertRanTimes(fn ($process) => $process->command === ['sudo', '-n', __FILE__, 'backup', 'start'], $times);
    }

    public function test_the_backups_are_for_administrators_who_confirm_their_password(): void
    {
        $destination = $this->destination();
        $person = User::factory()->create();

        foreach (['/backups', '/backups/status', '/backups/recovery-sheet', '/backups/destinations/'.$destination->id] as $url) {
            $this->actingAs($person)->get($url)->assertForbidden();
        }

        $this->actingAs($person)->post('/backups')->assertForbidden();
        $this->actingAs($person)->post("/backups/destinations/{$destination->id}/restore")->assertForbidden();
        $this->withSession(['auth.password_confirmed_at' => 0])->actingAs($this->admin)->get('/backups')->assertRedirect(route('password.confirm'));
        $this->actingAs($this->admin)->get('/backups/recovery-sheet')->assertRedirect(route('password.confirm'));
        $this->assertFalse(AuditEvent::where('action', AuditAction::RecoverySheetRead)->exists());
    }

    public function test_a_bucket_is_added_after_it_was_tried_and_its_secret_stays_here(): void
    {
        $this->actingAs($this->admin)->post('/backups/destinations', self::S3)->assertSessionHasNoErrors()->assertRedirect('/backups');

        $destination = BackupDestination::sole();
        $this->assertSame('very-secret', $destination->config['secret']);
        $this->assertSame('backups/hub at s3.example.com', $destination->place());
        $this->assertStringNotContainsString('very-secret', (string) $destination->getRawOriginal('config'));
        $this->assertSame(['hub.json'], $this->remote());
        $this->assertSame('Added: Backblaze', AuditEvent::where('action', AuditAction::BackupsChanged)->sole()->subject);

        $this->actingAs($this->admin)->get('/backups')->assertOk()->assertDontSee('very-secret')->assertInertia(fn (Assert $page) => $page
            ->component('server/backups')
            ->where('destinations.0.name', 'Backblaze')
            ->where('destinations.0.config.key', 'AKIA')
            ->missing('destinations.0.config.secret')
            ->where('settings', ['daily' => 7, 'weekly' => 4, 'monthly' => 12, 'mirrors' => false])
            ->where('sheet', 'never')
            ->where('nightly', true));
    }

    public function test_an_sftp_server_is_remembered_by_its_key(): void
    {
        $this->actingAs($this->admin)->post('/backups/destinations', self::SFTP)->assertSessionHasNoErrors();

        $destination = BackupDestination::sole();
        $this->assertSame('SHA256:nas.example.com', $destination->config['host_key']);
        $this->assertSame('hub@nas.example.com:2222:backups/hub', $destination->place());

        // Nothing written for the password: it stays. With the key it is forgotten.
        $this->put("/backups/destinations/{$destination->id}", ['name' => 'Office', 'password' => ''] + self::SFTP)->assertSessionHasNoErrors();
        $this->assertSame(['Office', 'open sesame'], [$destination->refresh()->name, $destination->config['password']]);
        $this->put("/backups/destinations/{$destination->id}", ['auth' => 'key', 'password' => ''] + self::SFTP)->assertSessionHasNoErrors();
        $this->assertNull($destination->refresh()->config['password']);
    }

    public function test_a_destination_that_does_not_work_is_not_saved(): void
    {
        $this->actingAs($this->admin);
        $this->post('/backups/destinations', ['secret' => 'wrong'] + self::S3)->assertSessionHasErrors(['connection' => 'Access denied.']);
        $this->post('/backups/destinations', ['endpoint' => 's3.example.com', 'bucket' => 'a/b', 'path' => 'a/../../b', 'secret' => ''] + self::S3)->assertSessionHasErrors(['endpoint', 'bucket', 'path', 'secret']);
        $this->post('/backups/destinations', ['path' => '/', 'host' => 'a b', 'password' => ''] + self::SFTP)->assertSessionHasErrors(['path', 'host', 'password']);
        $this->post('/backups/destinations', ['driver' => 'ftp'] + self::S3)->assertSessionHasErrors('driver');
        $this->assertSame(0, BackupDestination::count());

        $destination = $this->destination();
        $this->put("/backups/destinations/{$destination->id}", ['secret' => 'wrong'] + self::S3)->assertSessionHasErrors('connection');
        $this->assertSame('very-secret', $destination->refresh()->config['secret']);
    }

    public function test_the_page_writes_down_what_to_do_and_wakes_the_server(): void
    {
        $destination = $this->destination();
        $this->destination('two', 'Two')->update(['enabled' => false]);

        $this->actingAs($this->admin)->from('/backups')->post('/backups')->assertSessionHasNoErrors()->assertRedirect('/backups');
        $this->post('/backups');
        $this->assertWoken(2);
        $run = BackupRun::sole();
        $this->assertSame([$destination->id, BackupRun::BACKUP, BackupRun::QUEUED, $this->admin->id], [$run->backup_destination_id, $run->kind, $run->status, $run->user_id]);
        $this->get('/backups/status')->assertJsonPath('runs.0.status', 'queued')->assertJsonPath('runs.0.destination', 'Bucket');

        app(Worker::class)->work(fn () => null);
        $this->get('/backups/status')->assertExactJson(['runs' => []]);
        $this->get('/backups')->assertInertia(fn (Assert $page) => $page->where('runs.0.status', 'ok')->where('runs.0.user', $this->admin->name));

        $this->post("/backups/destinations/{$destination->id}/test")->assertSessionHasNoErrors();
        $this->assertSame(BackupRun::TEST, BackupRun::latest('id')->first()->kind);
    }

    public function test_what_the_server_refuses_is_not_done_later(): void
    {
        Process::fake(['*' => Process::result(errorOutput: "\e[1;31mERROR: the backup could not be started (systemd-run)\e[0m\n", exitCode: 1)]);
        $this->destination();

        $this->actingAs($this->admin)->post('/backups')->assertSessionHasErrors(['backups' => 'The backup could not be started (systemd-run)']);
        $this->assertSame(0, BackupRun::count());
    }

    public function test_a_hub_set_up_by_hand_starts_its_own_command(): void
    {
        config(['hub.server.admin' => '/nowhere/hub-admin']);
        $this->destination();

        $this->actingAs($this->admin)->post('/backups')->assertSessionHasNoErrors();
        Process::assertRan(fn ($process) => is_string($process->command) && str_contains($process->command, 'artisan hub:backup --queued'));
        $this->get('/backups')->assertInertia(fn (Assert $page) => $page->where('nightly', false));
    }

    public function test_without_a_destination_there_is_nothing_to_start(): void
    {
        $this->actingAs($this->admin)->post('/backups')->assertSessionHasErrors('backups');
        Process::assertNothingRan();
    }

    public function test_the_recovery_sheet_is_downloaded_and_goes_out_of_date(): void
    {
        $this->destination();
        $response = $this->actingAs($this->admin)->get('/backups/recovery-sheet')->assertOk()->assertDownload('hub-recovery.json');

        [$key, $destinations] = RecoverySheet::read($response->getContent());
        $this->assertSame(app(BackupSettings::class)->recoveryKey()->text, $key->text);
        $this->assertSame(['Bucket', 'very-secret'], [$destinations[0]->name, $destinations[0]->config['secret']]);
        $this->assertTrue(AuditEvent::where('action', AuditAction::RecoverySheetRead)->exists());
        $this->get('/backups')->assertInertia(fn (Assert $page) => $page->where('sheet', 'saved'));

        $this->post('/backups/destinations', self::SFTP)->assertSessionHasNoErrors();
        $this->get('/backups')->assertInertia(fn (Assert $page) => $page->where('sheet', 'old'));
        $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])->get('/backups/recovery-sheet')->assertStatus(409)->assertHeader('X-Inertia-Location', route('backups.index'));
    }

    public function test_how_long_backups_are_kept_is_changed(): void
    {
        $this->actingAs($this->admin)->put('/backups/settings', ['daily' => 0, 'weekly' => 1, 'monthly' => 1, 'mirrors' => false])->assertSessionHasErrors('daily');
        $this->put('/backups/settings', ['daily' => 14, 'weekly' => 0, 'monthly' => 3, 'mirrors' => true])->assertSessionHasNoErrors();

        $settings = app(BackupSettings::class);
        $this->assertSame([14, 0, 3, true], [$settings->retention()->daily, $settings->retention()->weekly, $settings->retention()->monthly, $settings->mirrors()]);
    }

    public function test_a_repository_is_restored_from_the_page(): void
    {
        $destination = $this->destination();
        $backup = $this->backUp($destination);
        $url = "/backups/destinations/{$destination->id}";

        $this->actingAs($this->admin)->get($url)->assertInertia(fn (Assert $page) => $page
            ->component('server/backup')
            ->where('error', null)
            ->where('snapshots', [$backup->snapshot])
            ->where('snapshot.repositories.0.name', 'shop/api')
            ->where('snapshot.repositories.0.here', 'shop/api')
            ->where('snapshot.repositories.0.project_id', $this->shop->id));

        $ask = ['snapshot' => $backup->snapshot, 'repository' => $this->api->storage_key];
        $this->post("{$url}/restore", $ask + ['mode' => 'copy'])->assertSessionHasErrors('project');
        $this->post("{$url}/restore", ['snapshot' => '../x'] + $ask + ['mode' => 'over'])->assertSessionHasErrors(['snapshot', 'mode']);
        $this->post("{$url}/restore", $ask + ['mode' => 'copy', 'project' => $this->shop->id])->assertSessionHasNoErrors();
        $this->assertWoken();
        app(Worker::class)->work(fn () => null);

        $this->assertTrue($this->shop->repositories()->where('slug', 'api-restored')->exists());
        $event = AuditEvent::where('action', AuditAction::RepositoryRestored)->sole();
        $this->assertSame($this->admin->id, $event->user_id);
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('runs.0.kind', 'restore')->where('runs.0.status', 'ok'));
    }

    public function test_a_destination_that_does_not_answer_says_so(): void
    {
        $destination = $this->destination();
        $destination->update(['config' => ['secret' => 'wrong'] + $destination->config]);

        $this->actingAs($this->admin)->get("/backups/destinations/{$destination->id}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('error', 'Access denied.')->where('snapshot', null)->where('snapshots', []));
    }

    public function test_the_menu_shows_administrators_that_something_is_wrong(): void
    {
        $destination = $this->destination();
        $trouble = fn (User $user) => $this->actingAs($user)->get('/projects')->inertiaProps('backups_in_trouble');

        $this->assertFalse($trouble($this->admin));
        $destination->forceFill(['failing_since' => now()])->save();
        $this->assertTrue($trouble($this->admin));
        $this->assertFalse($trouble(User::factory()->create()));

        $destination->forceFill(['failing_since' => null, 'last_ok_at' => now()->subDays(4)])->save();
        $this->assertTrue($trouble($this->admin));
        $this->actingAs($this->admin)->put("/backups/destinations/{$destination->id}/enabled", ['enabled' => false])->assertSessionHasNoErrors();
        $this->assertFalse($trouble($this->admin));
    }

    public function test_removing_a_destination_leaves_what_is_there(): void
    {
        $destination = $this->destination();
        $this->backUp($destination);
        $there = $this->remote();
        $running = $destination->runs()->create(['kind' => BackupRun::BACKUP, 'status' => BackupRun::RUNNING, 'pid' => getmypid(), 'started_at' => now()]);

        $this->actingAs($this->admin)->delete("/backups/destinations/{$destination->id}")->assertSessionHasErrors('backups');
        $running->delete();
        $this->delete("/backups/destinations/{$destination->id}")->assertSessionHasNoErrors();

        $this->assertSame([0, 0], [BackupDestination::count(), BackupRun::count()]);
        $this->assertSame($there, $this->remote());
    }
}
