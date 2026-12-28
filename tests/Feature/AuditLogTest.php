<?php

namespace Tests\Feature;

use App\Enums\AuditAction;
use App\Enums\ProjectRole;
use App\Models\AccessToken;
use App\Models\AuditEvent;
use App\Models\Project;
use App\Models\Repository;
use App\Models\User;
use App\Models\Webhook;
use App\Services\Audit\AuditLog;
use App\Services\Git\GitRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    private User $ada;

    private Project $shop;

    private Repository $api;

    private string $first;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ada = User::factory()->create(['name' => 'Ada', 'email' => 'ada@example.test']);
        $this->shop = Project::factory()->create(['slug' => 'shop', 'name' => 'Shop']);
        $this->shop->addMember($this->ada, ProjectRole::Owner);
        $this->api = $this->shop->repositories()->create(['name' => 'api', 'slug' => 'api', 'default_branch' => 'main']);
        $this->first = GitRepository::init($this->api->storagePath())->commitFile('main', null, 'README.md', "# api\n", 'First', 'Ada', 'ada@example.test');

        AuditEvent::query()->delete();
    }

    private function line(AuditAction $action): AuditEvent
    {
        return AuditEvent::where('action', $action)->sole();
    }

    public function test_sign_ins_are_written_down_with_where_they_came_from(): void
    {
        $this->withHeader('User-Agent', 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0');

        $this->post('/login', ['email' => 'Ada@example.test', 'password' => 'wrong']);
        $this->post('/login', ['email' => 'nobody@example.test', 'password' => 'wrong']);
        $this->post('/login', ['email' => 'ada@example.test', 'password' => 'password'])->assertRedirect('/dashboard');
        $this->post('/logout');

        $lines = AuditEvent::orderBy('id')->get();
        $this->assertSame([AuditAction::SignInFailed, AuditAction::SignInFailed, AuditAction::SignedIn, AuditAction::SignedOut], $lines->pluck('action')->all());
        $this->assertSame([$this->ada->id, null, $this->ada->id, $this->ada->id], $lines->pluck('user_id')->all());
        $this->assertSame(['nobody@example.test', 'browser', '127.0.0.1'], [$lines[1]->subject, $lines[1]->door, $lines[1]->ip]);
        $this->assertStringContainsString('Firefox', $lines[2]->agent);
        $this->assertStringNotContainsString('wrong', $lines->toJson());
    }

    public function test_too_many_wrong_passwords_are_written_down(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->post('/login', ['email' => 'ada@example.test', 'password' => 'wrong']);
        }

        $this->assertSame(5, AuditEvent::where('action', AuditAction::SignInFailed)->count());
        $this->assertSame($this->ada->id, $this->line(AuditAction::SignInBlocked)->user_id);
    }

    public function test_tokens_secrets_webhooks_and_members_leave_a_line_without_their_values(): void
    {
        $this->actingAs($this->ada)->withSession(['auth.password_confirmed_at' => time()]);

        $this->post('/settings/tokens', ['name' => 'laptop', 'access' => 'git']);
        $plain = session('new_token');
        $this->delete('/settings/tokens/'.$this->ada->accessTokens()->sole()->id);
        $this->post('/projects/shop/secrets', ['name' => 'STRIPE_KEY', 'value' => 'sk_live_value']);
        $this->delete('/projects/shop/secrets/'.$this->shop->secrets()->sole()->id);
        $webhook = Webhook::add($this->api, $this->ada, ['url' => 'https://203.0.113.7/hook/key-in-the-address', 'secret' => 'a-secret-of-the-webhook']);
        $this->delete('/projects/shop/api/integrations/webhooks/'.$webhook->id)->assertSessionHasNoErrors();
        $grace = User::factory()->create(['name' => 'Grace']);
        $this->shop->addMember($grace, ProjectRole::Reporter);
        $this->shop->addMember($grace, ProjectRole::Reporter);
        $this->shop->addMember($grace, ProjectRole::Developer);

        $this->assertSame([
            ['token.created', 'laptop (Git)'], ['token.revoked', 'laptop'],
            ['secret.set', 'STRIPE_KEY'], ['secret.deleted', 'STRIPE_KEY'],
            ['webhook.added', '203.0.113.7'], ['webhook.removed', '203.0.113.7'],
            ['member.added', 'Grace: reporter'], ['member.role_changed', 'Grace: reporter → developer'],
        ], AuditEvent::orderBy('id')->get()->map(fn (AuditEvent $event) => [$event->action->value, $event->subject])->all());
        $this->assertSame([$this->ada->id], AuditEvent::distinct()->pluck('user_id')->all());

        $everything = json_encode(DB::table('audit_events')->get());
        foreach ([$plain, 'sk_live_value', 'a-secret-of-the-webhook', 'key-in-the-address'] as $secret) {
            $this->assertStringNotContainsString($secret, $everything);
        }
    }

    public function test_a_new_project_and_repository_leave_a_line_each(): void
    {
        $this->actingAs($this->ada)->post('/projects', ['name' => 'Blog', 'stack' => 'laravel'])->assertSessionHasNoErrors();
        $this->post('/projects/blog/repositories', ['name' => 'web', 'readme' => true])->assertSessionHasNoErrors();

        $this->assertSame([AuditAction::ProjectCreated, AuditAction::RepositoryCreated], AuditEvent::orderBy('id')->pluck('action')->all());
        $this->assertSame('web', $this->line(AuditAction::RepositoryCreated)->repository->slug);
    }

    public function test_a_push_that_takes_commits_away_is_told_apart(): void
    {
        $git = $this->api->git();
        $second = $git->commitFile('main', $this->first, 'a.txt', "a\n", 'Second', 'Ada', 'ada@example.test');
        $other = $git->commitFile('other', $this->first, 'b.txt', "b\n", 'Other', 'Ada', 'ada@example.test', true);
        $audit = app(AuditLog::class);

        $audit->pushed($this->api, $this->ada, ['refs/heads/main' => $this->first], ['refs/heads/main' => $second, 'refs/heads/other' => $other, 'refs/tags/v1' => $second]);
        $pushed = $this->line(AuditAction::Pushed);
        $this->assertSame('main, other, refs/tags/v1', $pushed->subject);
        $this->assertSame(['ref' => 'main', 'before' => $this->first, 'after' => $second], $pushed->details['refs'][0]);
        $this->assertDatabaseMissing('audit_events', ['action' => 'code.force_pushed']);

        // main loses "Second", "other" goes away, and a new branch comes with them
        $audit->pushed($this->api, $this->ada, ['refs/heads/main' => $second, 'refs/heads/other' => $other], ['refs/heads/main' => $other, 'refs/heads/new' => $second]);
        $forced = $this->line(AuditAction::ForcePushed);
        $this->assertSame('main, other', $forced->subject);
        $this->assertSame([$other, null], array_column($forced->details['refs'], 'after'));
        $this->assertSame(2, AuditEvent::where('action', AuditAction::Pushed)->count());

        // Nothing moved, nothing to say
        $before = AuditEvent::count();
        $audit->pushed($this->api, $this->ada, ['refs/heads/main' => $other], ['refs/heads/main' => $other]);
        $this->assertSame($before, AuditEvent::count());
    }

    public function test_an_edit_in_the_browser_is_a_push(): void
    {
        $this->actingAs($this->ada)->put('/projects/shop/api/edit/main/README.md', ['content' => "# API\n", 'message' => 'Edit', 'base' => $this->first, 'target' => 'current'])->assertSessionHasNoErrors();

        $this->assertSame([$this->ada->id, 'main', 'browser'], [$this->line(AuditAction::Pushed)->user_id, $this->line(AuditAction::Pushed)->subject, $this->line(AuditAction::Pushed)->door]);
    }

    public function test_fetches_have_one_line_an_hour(): void
    {
        [, $plain] = AccessToken::issue($this->ada, 'laptop');
        $fetch = fn () => $this->call('POST', '/git/shop/api.git/git-upload-pack', server: ['HTTP_AUTHORIZATION' => 'Basic '.base64_encode('git:'.$plain), 'CONTENT_TYPE' => 'application/x-git-upload-pack-request', 'HTTP_USER_AGENT' => 'git/2.47.1'], content: '0000');

        $fetch();
        $fetch();
        $this->assertSame(['https', 'git/2.47.1', $this->api->id], [$this->line(AuditAction::Fetched)->door, $this->line(AuditAction::Fetched)->agent, $this->line(AuditAction::Fetched)->repository_id]);

        $this->travel(61)->minutes();
        $fetch();
        $this->assertSame(2, AuditEvent::where('action', AuditAction::Fetched)->count());
    }

    public function test_a_download_is_written_down(): void
    {
        $this->actingAs($this->ada)->get('/projects/shop/api/archive/main.zip')->assertOk();

        $this->assertSame('main', $this->line(AuditAction::Downloaded)->subject);
    }

    public function test_only_the_owners_of_a_project_see_its_log(): void
    {
        foreach ([ProjectRole::Maintainer, ProjectRole::Developer, ProjectRole::Reporter] as $role) {
            $member = User::factory()->create();
            $this->shop->addMember($member, $role);
            $this->actingAs($member)->get('/projects/shop/-/audit')->assertForbidden();
            $this->get('/projects/shop/-/audit.csv')->assertForbidden();
            $this->get('/projects/shop')->assertInertia(fn (Assert $page) => $page->where('can.own', false));
        }

        $this->actingAs(User::factory()->create())->get('/projects/shop/-/audit')->assertNotFound();
        $this->actingAs($this->ada)->get('/projects/shop')->assertInertia(fn (Assert $page) => $page->where('can.own', true));
        $this->get('/projects/shop/-/audit')->assertInertia(fn (Assert $page) => $page->component('projects/audit')->has('events', 3)->has('people', 4));
    }

    public function test_the_log_of_a_project_is_filtered_and_downloaded(): void
    {
        $grace = User::factory()->create(['name' => 'Grace']);
        $audit = app(AuditLog::class);
        $audit->record(AuditAction::Pushed, $this->ada, $this->api, '=HYPERLINK("https://evil.test")');
        $audit->record(AuditAction::Downloaded, $grace, $this->api, 'main');
        $audit->record(AuditAction::Pushed, $this->ada, Project::factory()->create(), 'elsewhere');

        $this->actingAs($this->ada);
        $this->get('/projects/shop/-/audit')->assertInertia(fn (Assert $page) => $page->has('events', 2)->where('events.0.actor', 'Grace')->where('events.0.action', 'Downloaded as a ZIP'));
        $this->get('/projects/shop/-/audit?action=code.pushed')->assertInertia(fn (Assert $page) => $page->has('events', 1)->where('events.0.actor', 'Ada'));
        $this->get('/projects/shop/-/audit?person='.$grace->id)->assertInertia(fn (Assert $page) => $page->has('events', 1));
        $this->get('/projects/shop/-/audit?action=nonsense')->assertSessionHasErrors('action');

        $csv = $this->get('/projects/shop/-/audit.csv?action=code.pushed')->streamedContent();
        $this->assertStringContainsString('code.pushed,Ada,api,"\'=HYPERLINK', $csv);
        $this->assertStringNotContainsString('elsewhere', $csv);
        $this->assertStringNotContainsString('Grace', $csv);
    }

    public function test_a_person_sees_their_own_activity_and_nothing_else(): void
    {
        app(AuditLog::class)->record(AuditAction::Pushed, User::factory()->create(['name' => 'Grace']), $this->api, 'main');
        app(AuditLog::class)->record(AuditAction::Downloaded, $this->ada, $this->api, 'v1');

        $this->actingAs($this->ada)->get('/settings/activity')->assertInertia(fn (Assert $page) => $page
            ->component('settings/activity')->has('events', 1)->where('events.0.subject', 'v1')->where('events.0.project.slug', 'shop')->where('events.0.repository', 'api'));
    }

    public function test_the_lines_stay_when_the_account_goes(): void
    {
        // A project needs an owner: hers gets another one first
        $this->shop->addMember(User::factory()->create(), ProjectRole::Owner);
        $this->actingAs($this->ada)->delete('/settings/profile', ['password' => 'password'])->assertRedirect('/');

        $line = $this->line(AuditAction::AccountDeleted);
        $this->assertSame([null, 'Ada'], [$line->user_id, $line->actor]);
    }

    public function test_old_lines_go_away(): void
    {
        config(['hub.audit.days' => 30]);
        $this->travel(-31)->days();
        app(AuditLog::class)->record(AuditAction::SignedIn, $this->ada);
        $this->travelBack();
        app(AuditLog::class)->record(AuditAction::SignedOut, $this->ada);

        app(AuditLog::class)->forget();
        $this->assertSame([AuditAction::SignedOut], AuditEvent::pluck('action')->all());

        config(['hub.audit.days' => 0]);
        $this->travel(9999)->days();
        $this->assertSame(0, app(AuditLog::class)->forget());
    }

    public function test_the_server_reads_the_whole_log(): void
    {
        app(AuditLog::class)->record(AuditAction::Pushed, $this->ada, $this->api, 'main');
        app(AuditLog::class)->record(AuditAction::SignInFailed, null, subject: 'nobody@example.test');

        $this->assertSame(0, Artisan::call('hub:audit'));
        $this->assertMatchesRegularExpression('#Pushed +ada@example.test  shop/api  main  \(Server\)\n.*Sign-in failed .*nobody@example.test#', Artisan::output());

        Artisan::call('hub:audit', ['--json' => true, '--person' => 'nobody@example.test']);
        $this->assertSame(['account.sign_in_failed', 'nobody@example.test'], array_values(array_intersect_key(json_decode(Artisan::output(), true), ['action' => 0, 'subject' => 0])));

        Artisan::call('hub:audit', ['--project' => 'shop', '--action' => 'code.pushed']);
        $this->assertSame(1, substr_count(Artisan::output(), "\n"));
        $this->assertSame(1, Artisan::call('hub:audit', ['--action' => 'nonsense']));
    }

    public function test_a_log_that_cannot_be_written_locks_nobody_out(): void
    {
        DB::statement('drop table audit_events');

        $this->post('/login', ['email' => 'ada@example.test', 'password' => 'password'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($this->ada);
    }
}
