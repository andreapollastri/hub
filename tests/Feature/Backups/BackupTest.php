<?php

namespace Tests\Feature\Backups;

use App\Enums\AuditAction;
use App\Enums\Ecosystem;
use App\Enums\ProjectRole;
use App\Models\AuditEvent;
use App\Models\BackupDestination;
use App\Models\BackupRun;
use App\Models\Package;
use App\Models\Project;
use App\Models\Repository;
use App\Models\User;
use App\Notifications\BackupFailed;
use App\Services\Backups\BackupException;
use App\Services\Backups\BackupSettings;
use App\Services\Backups\Manifest;
use App\Services\Backups\Places;
use App\Services\Backups\RecoverySheet;
use App\Services\Backups\Retention;
use App\Services\Backups\Sealer;
use App\Services\Git\GitRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use PDO;
use Symfony\Component\Process\Process;
use Tests\Concerns\WithBackups;
use Tests\TestCase;

class BackupTest extends TestCase
{
    use WithBackups;

    private User $ada;

    private Project $shop;

    private Repository $api;

    private Repository $empty;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBackups();
        $this->travelTo('2026-12-28 03:17:00');

        $this->ada = User::factory()->create(['name' => 'Ada', 'email' => 'ada@example.test']);
        $this->shop = Project::factory()->create(['slug' => 'shop', 'name' => 'Shop']);
        $this->shop->addMember($this->ada, ProjectRole::Owner);
        $this->api = $this->shop->repositories()->create(['name' => 'API', 'slug' => 'api', 'description' => 'The API', 'default_branch' => 'main']);
        $this->empty = $this->shop->repositories()->create(['name' => 'Web', 'slug' => 'web', 'default_branch' => 'main']);
        GitRepository::init($this->empty->storagePath());
        $git = GitRepository::init($this->api->storagePath());
        $git->commitFile('main', null, 'README.md', "# api\n", 'First', 'Ada', 'ada@example.test');
        $this->git('tag', '-a', 'v1.0.0', '-m', 'One', 'main');
        $this->git('tag', 'light', 'main');
        $this->git('branch', 'feature/login', 'main');
    }

    protected function tearDown(): void
    {
        $this->tearDownBackups();

        parent::tearDown();
    }

    private function git(string ...$arguments): string
    {
        return (new Process(['git', '-c', 'user.name=Ada', '-c', 'user.email=ada@example.test', '--git-dir', $this->api->storagePath(), ...$arguments]))->mustRun()->getOutput();
    }

    private function commit(string $text): string
    {
        $git = $this->api->git();

        return $git->commitFile('main', $git->resolveCommit('main'), 'README.md', $text, 'Change', 'Ada', 'ada@example.test');
    }

    private function manifest(BackupRun $run): Manifest
    {
        return app(Places::class)->open($run->destination)->manifest($run->snapshot, app(BackupSettings::class)->recoveryKey());
    }

    private function open(string $path): string
    {
        $to = $this->box.'/opened-'.bin2hex(random_bytes(4));
        (new Sealer(app(BackupSettings::class)->recoveryKey()))->open($this->box.'/remote/hub/'.$path, $to);

        return $to;
    }

    public function test_a_backup_is_one_zip_for_each_repository_and_one_for_hub(): void
    {
        $run = $this->backUp($this->destination());

        $this->assertSame(BackupRun::OK, $run->status, (string) $run->message);
        $this->assertSame('20261228-031700', $run->snapshot);
        $manifest = $this->manifest($run);
        [$api, $web] = $manifest->repositories;
        $files = $this->remote();
        sort($files);
        $this->assertSame(['README.txt', 'hub.json', $api['path'], $web['path'], 'snapshots/20261228-031700/hub.zip', 'snapshots/20261228-031700/manifest.json'], $files);
        $this->assertMatchesRegularExpression('#^repositories/shop/api/20261228-031700-[0-9a-f]{8}\.zip$#', $api['path']);
        $this->assertSame($run->size, $run->uploaded);

        // Without Hub: unzip, git clone
        $opened = $this->open($api['path']);
        (new Process(['git', 'clone', '-q', $opened.'/repository.bundle', $opened.'/clone']))->mustRun();
        $this->assertSame("# api\n", file_get_contents($opened.'/clone/README.md'));
        $about = json_decode(file_get_contents($opened.'/repository.json'), true);
        $this->assertSame(['shop', 'api', 'The API'], [$about['project'], $about['repository'], $about['description']]);
        $this->assertSame(['refs/heads/feature/login', 'refs/heads/main', 'refs/tags/light', 'refs/tags/v1.0.0'], array_keys($about['refs']));
        $this->assertFileDoesNotExist($this->open($web['path']).'/repository.bundle');

        $hub = $this->open('snapshots/20261228-031700/hub.zip');
        $projects = json_decode(file_get_contents($hub.'/projects.json'), true);
        $this->assertSame([['email' => 'ada@example.test', 'role' => 'owner']], $projects['projects'][0]['members']);
        $this->assertSame($api['path'], $projects['projects'][0]['repositories'][0]['zip']);
        $this->assertFileExists($hub.'/env.txt');
        $this->assertSame([], glob($this->box.'/work/*'));
    }

    public function test_the_copy_of_the_database_leaves_the_sessions_out(): void
    {
        DB::table('sessions')->insert(['id' => 'stolen', 'user_id' => $this->ada->id, 'payload' => 'x', 'last_activity' => time()]);
        $this->backUp($this->destination());

        $copy = new PDO('sqlite:'.$this->open('snapshots/20261228-031700/hub.zip').'/database.sqlite');
        $this->assertSame('ada@example.test', $copy->query('SELECT email FROM users')->fetchColumn());
        $this->assertSame(0, (int) $copy->query('SELECT count(*) FROM sessions')->fetchColumn());
        $this->assertSame(0, (int) $copy->query('SELECT count(*) FROM backup_runs')->fetchColumn());
        $this->assertSame(1, DB::table('sessions')->count());
    }

    public function test_only_what_changed_is_sent_again(): void
    {
        $destination = $this->destination();
        $first = $this->manifest($this->backUp($destination));

        $this->travel(1)->days();
        $second = $this->backUp($destination);
        $this->assertSame($first->repositories[0]['path'], $this->manifest($second)->repositories[0]['path']);
        $this->assertSame($this->manifest($second)->archive['size'], $second->uploaded);

        $this->travel(1)->days();
        $this->commit("# api 2\n");
        $third = $this->manifest($this->backUp($destination));
        $this->assertNotSame($first->repositories[0]['path'], $third->repositories[0]['path']);
        $this->assertSame($first->repositories[1]['path'], $third->repositories[1]['path']);

        // One that disappeared from there is sent again, although nothing changed here
        unlink($this->box.'/remote/hub/'.$third->repositories[0]['path']);
        $this->travel(1)->days();
        $fourth = $this->manifest($this->backUp($destination));
        $this->assertFileExists($this->box.'/remote/hub/'.$fourth->repositories[0]['path']);
    }

    public function test_old_backups_go_away_with_the_zips_only_they_needed(): void
    {
        app(BackupSettings::class)->change(new Retention(daily: 2, weekly: 0, monthly: 0), false);
        $destination = $this->destination();
        $paths = [];

        foreach ([1, 2, 3] as $day) {
            $this->commit("# day {$day}\n");
            $paths[$day] = $this->manifest($this->backUp($destination))->repositories[0]['path'];
            $this->travel(1)->days();
        }

        // What a backup that was cut short leaves
        File::ensureDirectoryExists($this->box.'/remote/hub/snapshots/20261201-000000');
        touch($this->box.'/remote/hub/snapshots/20261201-000000/hub.zip');
        $this->commit("# day 4\n");
        $last = $this->backUp($destination);

        $this->assertSame(BackupRun::OK, $last->status, (string) $last->message);
        $this->assertNotContains($paths[1], $this->remote());
        $this->assertNotContains($paths[2], $this->remote());
        $this->assertContains($paths[3], $this->remote());
        $this->assertNotContains('snapshots/20261201-000000/hub.zip', $this->remote());
        $this->assertSame(['20261231-031700', '20261230-031700'], app(Places::class)->open($destination)->snapshots());
    }

    public function test_nothing_is_deleted_when_a_backup_that_stays_cannot_be_read(): void
    {
        $destination = $this->destination();
        $first = $this->backUp($destination);
        file_put_contents($this->box.'/remote/hub/snapshots/'.$first->snapshot.'/manifest.json', '{}');
        $this->travel(1)->days();
        $this->commit("# new\n");

        $run = $this->backUp($destination);

        $this->assertSame(BackupRun::WARNING, $run->status);
        $this->assertStringContainsString('could not be cleaned up', $run->message);
        $this->assertCount(2, array_filter($this->remote(), fn (string $path) => str_starts_with($path, 'repositories/shop/api/')));
    }

    public function test_a_broken_repository_does_not_stop_the_others_and_keeps_its_last_copy(): void
    {
        $destination = $this->destination();
        $good = $this->manifest($this->backUp($destination))->repositories[0];
        File::deleteDirectory($this->api->storagePath());
        $this->empty->git()->commitFile('main', null, 'index.html', 'hello', 'First', 'Ada', 'ada@example.test');
        $this->travel(1)->days();

        $run = $this->backUp($destination);

        $this->assertSame(BackupRun::WARNING, $run->status);
        $this->assertStringContainsString('shop/api was not saved', $run->message);
        $this->assertStringContainsString('The copy of 2026-12-28 is kept', $run->message);
        $manifest = $this->manifest($run);
        $this->assertSame($good['path'], $manifest->repositories[0]['path']);
        $this->assertSame(1, $manifest->repositories[1]['branches']);
        $this->assertNotNull($destination->refresh()->last_ok_at);
    }

    public function test_packages_have_zips_of_their_own(): void
    {
        foreach (['@acme/ui' => Package::PRIVATE, 'left-pad' => Package::MIRROR] as $name => $kind) {
            $package = new Package(['ecosystem' => Ecosystem::Npm, 'name' => $name, 'kind' => $kind]);
            $package->project_id = $kind === Package::PRIVATE ? $this->shop->id : null;
            $package->save();
            File::ensureDirectoryExists($package->directory().'/archives');
            file_put_contents($package->directory().'/archives/1.tgz', 'archive of '.$name);
            file_put_contents($package->directory().'/client.json', 'made again when needed');
        }

        $destination = $this->destination();
        $manifest = $this->manifest($this->backUp($destination));
        $this->assertSame(['npm:@acme/ui'], array_column($manifest->packages, 'key'));
        $opened = $this->open($manifest->packages[0]['path']);
        $this->assertSame('archive of @acme/ui', file_get_contents($opened.'/files/archives/1.tgz'));
        $this->assertFileDoesNotExist($opened.'/files/client.json');

        app(BackupSettings::class)->change(new Retention, true);
        $this->travel(1)->days();
        $this->assertSame(['npm:@acme/ui', 'npm:left-pad'], array_column($this->manifest($this->backUp($destination))->packages, 'key'));
    }

    public function test_a_repository_comes_back_beside_the_one_that_is_there(): void
    {
        $destination = $this->destination();
        $heads = $this->api->git()->heads();
        $backup = $this->backUp($destination);
        $new = $this->commit("# changed\n");

        $run = $this->perform($destination, BackupRun::RESTORE, $backup->snapshot, ['repository' => $this->api->storage_key, 'mode' => 'copy', 'project' => $this->shop->id]);

        $this->assertSame(BackupRun::OK, $run->status, (string) $run->message);
        $copy = $this->shop->repositories()->where('slug', 'api-restored')->sole();
        $this->assertSame($heads, $copy->git()->heads());
        $this->assertSame('main', $copy->git()->headBranch());
        $this->assertSame('API (restored)', $copy->name);
        $this->assertSame($new, $this->api->git()->resolveCommit('main'));

        $this->perform($destination, BackupRun::RESTORE, $backup->snapshot, ['repository' => $this->api->storage_key, 'mode' => 'copy', 'project' => $this->shop->id]);
        $this->assertTrue($this->shop->repositories()->where('slug', 'api-restored-2')->exists());
        $this->assertSame(2, AuditEvent::where('action', AuditAction::RepositoryRestored)->count());
    }

    public function test_a_repository_becomes_what_it_was_and_nothing_is_lost(): void
    {
        $destination = $this->destination();
        $heads = $this->api->git()->heads();
        $backup = $this->backUp($destination);
        $new = $this->commit("# a mistake\n");
        $this->git('branch', '-D', 'feature/login');
        $this->git('branch', 'later', 'main');
        $this->travel(1)->hours();

        $run = $this->perform($destination, BackupRun::RESTORE, $backup->snapshot, ['repository' => $this->api->storage_key, 'mode' => 'replace']);

        $this->assertSame(BackupRun::OK, $run->status, (string) $run->message);
        $this->assertSame($heads, $this->api->git()->heads());
        $this->assertSame($new, trim($this->git('rev-parse', 'refs/hub/before-restore/20261228-041700/heads/main')));
        $this->assertSame($new, trim($this->git('rev-parse', 'refs/hub/before-restore/20261228-041700/heads/later')));
        $this->assertTrue(AuditEvent::where('action', AuditAction::ForcePushed)->exists());
        $this->assertSame(2, Repository::count());
    }

    public function test_a_repository_that_is_gone_comes_back_as_it_was(): void
    {
        $destination = $this->destination();
        $backup = $this->backUp($destination);
        $key = $this->api->storage_key;
        File::deleteDirectory($this->api->storagePath());
        $this->api->delete();

        $replace = $this->perform($destination, BackupRun::RESTORE, $backup->snapshot, ['repository' => $key, 'mode' => 'replace']);
        $this->assertSame(BackupRun::FAILED, $replace->status);
        $this->assertStringContainsString('restore it as a new one', $replace->message);
        $this->assertNull($destination->refresh()->failing_since);

        $this->perform($destination, BackupRun::RESTORE, $backup->snapshot, ['repository' => $key, 'mode' => 'copy']);
        $this->assertSame(['API', 'The API'], array_values($this->shop->repositories()->where('slug', 'api')->sole()->only('name', 'description')));
    }

    public function test_a_zip_somebody_changed_is_not_restored(): void
    {
        $destination = $this->destination();
        $backup = $this->backUp($destination);
        $manifest = $this->manifest($backup);
        $file = $this->box.'/remote/hub/'.$manifest->repositories[0]['path'];
        file_put_contents($file, strrev(file_get_contents($file)));

        $run = $this->perform($destination, BackupRun::RESTORE, $backup->snapshot, ['repository' => $this->api->storage_key, 'mode' => 'copy']);
        $this->assertSame(BackupRun::FAILED, $run->status);
        $this->assertStringContainsString('damaged, or somebody changed it', $run->message);
        $this->assertSame(2, Repository::count());

        // Nor is a list that points somewhere else
        $list = $this->box.'/remote/hub/snapshots/'.$backup->snapshot.'/manifest.json';
        file_put_contents($list, str_replace($manifest->repositories[0]['sha256'], hash_file('sha256', $file), file_get_contents($list)));
        $this->expectExceptionMessage('changed by somebody without the recovery key');
        $this->manifest($backup);
    }

    public function test_everything_comes_back_with_the_recovery_sheet(): void
    {
        $package = new Package(['ecosystem' => Ecosystem::Npm, 'name' => '@acme/ui', 'kind' => Package::PRIVATE]);
        $package->project_id = $this->shop->id;
        $package->save();
        File::ensureDirectoryExists($package->directory().'/archives');
        file_put_contents($package->directory().'/archives/1.tgz', 'archive');

        $heads = $this->api->git()->heads();
        $this->backUp($this->destination());
        file_put_contents($this->box.'/sheet.json', app(RecoverySheet::class)->write());

        // A new server: another database, that knows nothing
        BackupDestination::query()->delete();
        DB::table('settings')->delete();
        $repositories = config('hub.repositories_path');

        $this->artisan('hub:backup-fetch', ['to' => $this->box.'/restored', '--sheet' => $this->box.'/sheet.json', '--look' => true])
            ->expectsOutputToContain('2 repositories and 1 package,')->assertSuccessful();
        $this->assertDirectoryDoesNotExist($this->box.'/restored');
        $this->artisan('hub:backup-fetch', ['to' => $this->box.'/restored', '--sheet' => $this->box.'/sheet.json'])->assertSuccessful();

        $restored = $this->box.'/restored';
        $database = new PDO('sqlite:'.$restored.'/database.sqlite');
        $this->assertSame('ada@example.test', $database->query('SELECT email FROM users')->fetchColumn());
        $path = str_replace($repositories, $restored.'/repositories', (string) (new Repository)->forceFill(['storage_key' => $this->api->storage_key])->storagePath());
        $this->assertSame($heads, (new GitRepository($path))->heads());
        $this->assertSame('archive', file_get_contents($package->directory().'/archives/1.tgz'));
        $this->assertStringStartsWith($restored, $package->directory());
        $this->assertFileExists($restored.'/packages-are-partial');
        $this->assertDirectoryDoesNotExist($restored.'/work');
        $this->assertDoesNotMatchRegularExpression('/^(?!APP_KEY=|MAIL_|HUB_)/m', trim(file_get_contents($restored.'/env')) ?: 'APP_KEY=');
    }

    public function test_the_wrong_recovery_key_opens_nothing(): void
    {
        $this->backUp($this->destination());
        $sheet = json_decode(app(RecoverySheet::class)->write(), true);
        $sheet['recovery_key'] = 'AAAA-BBBB-CCCC-DDDD-EEEE-FFFF-GGGG-HHHH';
        file_put_contents($this->box.'/sheet.json', json_encode($sheet));

        $this->artisan('hub:backup-fetch', ['to' => $this->box.'/restored', '--sheet' => $this->box.'/sheet.json'])
            ->expectsOutputToContain('another recovery key')->assertFailed();
    }

    public function test_the_test_opens_the_last_backup_and_finds_what_is_missing(): void
    {
        $destination = $this->destination();
        $backup = $this->backUp($destination);

        $run = $this->perform($destination, BackupRun::TEST);
        $this->assertSame([BackupRun::OK, 'The database and shop/api came back whole.'], [$run->status, $run->message]);
        $this->assertNotNull($destination->refresh()->tested_at);
        $this->assertSame('The database and shop/web came back whole.', $this->perform($destination, BackupRun::TEST)->message);

        unlink($this->box.'/remote/hub/'.$this->manifest($backup)->repositories[1]['path']);
        $run = $this->perform($destination, BackupRun::TEST);
        $this->assertSame(BackupRun::FAILED, $run->status);
        $this->assertStringContainsString('1 of the zips of the last backup are gone', $run->message);
        $this->assertNotNull($destination->refresh()->failing_since);
    }

    public function test_two_hubs_do_not_share_a_directory(): void
    {
        File::ensureDirectoryExists($this->box.'/remote/hub');
        file_put_contents($this->box.'/remote/hub/hub.json', json_encode(['id' => 'another', 'url' => 'https://other.example.com']));

        $run = $this->backUp($this->destination());

        $this->assertSame(BackupRun::FAILED, $run->status);
        $this->assertStringContainsString('another Hub are there already (https://other.example.com)', $run->message);
        $this->assertSame(['hub.json'], $this->remote());
    }

    public function test_administrators_hear_of_a_failure_once(): void
    {
        Notification::fake();
        config(['mail.default' => 'smtp']);
        $this->ada->forceFill(['is_admin' => true])->save();
        $destination = $this->destination();
        $destination->update(['config' => ['secret' => 'wrong'] + $destination->config]);

        $this->assertSame([BackupRun::FAILED, 'Access denied.'], array_values($this->backUp($destination)->only('status', 'message')));
        $this->backUp($destination);
        Notification::assertSentToTimes($this->ada, BackupFailed::class, 1);

        $destination->refresh()->update(['config' => ['secret' => 'right'] + $destination->config]);
        $this->backUp($destination);
        $this->assertNull($destination->refresh()->failing_since);
    }

    public function test_the_night_backs_up_every_destination_and_tests_once_a_week(): void
    {
        $this->destination('one', 'One');
        $this->destination('two', 'Two')->update(['enabled' => false]);

        $this->artisan('hub:backup', ['--night' => true])->assertSuccessful();
        $this->assertSame([BackupRun::BACKUP, BackupRun::TEST], BackupRun::orderBy('id')->pluck('kind')->all());
        $this->assertSame([], $this->remote('two'));

        $this->travel(1)->days();
        $this->artisan('hub:backup', ['--night' => true])->assertSuccessful();
        $this->assertSame(1, BackupRun::where('kind', BackupRun::TEST)->count());
        $this->travel(6)->days();
        $this->artisan('hub:backup', ['--night' => true])->assertSuccessful();
        $this->assertSame(2, BackupRun::where('kind', BackupRun::TEST)->count());
    }

    public function test_a_run_that_was_cut_short_is_closed_by_the_next(): void
    {
        File::makeDirectory($this->box.'/work/work-0a1b2c', recursive: true);
        $destination = $this->destination();
        $lost = $destination->runs()->create(['kind' => BackupRun::BACKUP, 'status' => BackupRun::RUNNING, 'pid' => 2 ** 30, 'started_at' => now()]);
        $this->assertTrue($lost->isLost());

        $this->artisan('hub:backup', ['--queued' => true])->assertSuccessful();

        $this->assertSame(BackupRun::FAILED, $lost->refresh()->status);
        $this->assertDirectoryDoesNotExist($this->box.'/work/work-0a1b2c');
    }

    public function test_how_long_backups_are_kept(): void
    {
        $names = [];

        for ($day = 0; $day < 400; $day++) {
            $names[] = now()->subDays($day)->format('Ymd').'-031700';
        }

        $names[] = now()->format('Ymd').'-120000';
        $keep = (new Retention(7, 4, 12))->keep($names);

        $this->assertSame('20261228-120000', $keep[0]);
        $this->assertNotContains('20261228-031700', $keep);
        $this->assertContains('20261222-031700', $keep);
        $this->assertContains('20261213-031700', $keep);
        $this->assertContains('20260131-031700', $keep);
        $this->assertNotContains('20251231-031700', $keep);
        $this->assertCount(20, $keep);
        $this->assertSame(['20261228-120000'], (new Retention(0, 0, 0))->keep($names));
    }

    public function test_a_sheet_that_lacks_something_says_what(): void
    {
        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('lacks: secret');

        RecoverySheet::read((string) json_encode(['recovery_key' => 'AAAA', 'destinations' => [['driver' => 's3', 'bucket' => 'b', 'key' => 'k']]]));
    }
}
