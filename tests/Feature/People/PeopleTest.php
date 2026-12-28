<?php

namespace Tests\Feature\People;

use App\Enums\AuditAction;
use App\Enums\ProjectRole;
use App\Http\Middleware\KnowThePerson;
use App\Models\AccessToken;
use App\Models\AuditEvent;
use App\Models\Invitation;
use App\Models\Project;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\People\PeopleSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PeopleTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $sara;

    private Project $shop;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        $this->admin = User::factory()->create(['name' => 'Ada', 'email' => 'ada@example.com']);
        $this->admin->forceFill(['is_admin' => true])->save();
        $this->sara = User::factory()->create(['name' => 'Sara', 'email' => 'sara@example.com']);
        $this->shop = Project::factory()->create(['name' => 'Shop', 'slug' => 'shop']);
        $this->shop->addMember($this->sara, ProjectRole::Owner);
        $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()]);
    }

    public function test_the_pages_are_for_administrators(): void
    {
        $this->get('/people')->assertInertia(fn (Assert $page) => $page->component('server/people')
            ->has('people', 2)->where('people.1.projects.0', ['slug' => 'shop', 'name' => 'Shop', 'role' => 'owner'])
            ->has('projects', 1)->where('projects.0.members_count', 1)->where('settings.invitations', 'admins'));
        $this->get('/people/'.$this->sara->id)->assertInertia(fn (Assert $page) => $page->component('server/person')->where('only_owner_of', ['Shop'])->where('is_me', false));

        $this->actingAs($this->sara)->get('/people')->assertForbidden();
        $this->get('/people/'.$this->admin->id)->assertForbidden();
        $this->put('/people/'.$this->sara->id.'/admin', ['admin' => true])->assertForbidden();
    }

    public function test_a_person_is_put_in_projects_and_taken_out(): void
    {
        $grace = User::factory()->create();

        $this->put("/people/{$grace->id}/projects/shop", ['role' => 'maintainer'])->assertSessionHasNoErrors();
        $this->assertSame(ProjectRole::Maintainer, $this->shop->roleOf($grace));
        $this->put("/people/{$grace->id}/projects/shop", ['role' => null])->assertSessionHasNoErrors();
        $this->assertNull($this->shop->roleOf($grace));
        $this->put("/people/{$this->sara->id}/projects/shop", ['role' => null])->assertSessionHasErrors('member');
    }

    public function test_an_invitation_opens_many_projects_at_once(): void
    {
        Project::factory()->create(['slug' => 'blog']);

        $this->post('/people/invitations', ['email' => 'New@example.com', 'name' => 'New', 'projects' => [['slug' => 'shop', 'role' => 'developer'], ['slug' => 'blog', 'role' => 'reporter']]])->assertSessionHasNoErrors();
        $this->assertSame(['new@example.com', 2], [Invitation::sole()->email, Invitation::sole()->projects()->count()]);

        $this->post('/people/invitations', ['email' => 'other@example.com', 'projects' => [['slug' => 'nope', 'role' => 'developer']]])->assertSessionHasErrors('projects.0.slug');
        // Without a project too: they will create their own
        $this->post('/people/invitations', ['email' => 'other@example.com'])->assertSessionHasNoErrors();
        $this->delete('/people/invitations/'.Invitation::firstWhere('email', 'other@example.com')->id);
        $this->assertSame(1, Invitation::count());
    }

    public function test_a_suspended_account_opens_nothing(): void
    {
        [, $plain] = AccessToken::issue($this->sara, 'laptop');
        $this->assertNotNull(AccessToken::findUsable($plain));

        $this->put("/people/{$this->sara->id}/suspended", ['suspended' => true])->assertSessionHasNoErrors();
        $this->assertNull(AccessToken::findUsable($plain));

        auth()->logout();
        $this->post('/login', ['email' => 'sara@example.com', 'password' => 'wrong'])->assertSessionHasErrors(['email' => __('auth.failed')]);
        $this->post('/login', ['email' => 'sara@example.com', 'password' => 'password'])->assertSessionHasErrors(['email' => KnowThePerson::MESSAGE]);
        $this->assertGuest();

        // A session that was open, or a passkey
        $this->actingAs($this->sara->fresh())->get('/projects')->assertRedirect('/login');
        $this->assertGuest();

        $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()])->put("/people/{$this->sara->id}/suspended", ['suspended' => false]);
        $this->assertNotNull(AccessToken::findUsable($plain));
    }

    public function test_there_is_always_an_administrator_who_can_act(): void
    {
        $this->put("/people/{$this->admin->id}/admin", ['admin' => false])->assertSessionHasErrors('account');
        $this->put("/people/{$this->admin->id}/suspended", ['suspended' => true])->assertSessionHasErrors('account');

        $this->put("/people/{$this->sara->id}/admin", ['admin' => true])->assertSessionHasNoErrors();
        $this->put("/people/{$this->sara->id}/suspended", ['suspended' => true])->assertSessionHasNoErrors();
        $this->put("/people/{$this->admin->id}/admin", ['admin' => false])->assertSessionHasErrors('account');

        $this->put("/people/{$this->sara->id}/suspended", ['suspended' => false]);
        $this->put("/people/{$this->admin->id}/admin", ['admin' => false])->assertRedirect('/projects');
        $this->assertFalse($this->admin->fresh()->isAdmin());
    }

    public function test_a_link_for_a_new_password_works(): void
    {
        $this->post("/people/{$this->sara->id}/password-link")->assertSessionHasNoErrors();
        $link = session('secret_link')['link'];
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);

        auth()->logout();
        $this->get($link)->assertOk();
        $this->post('/reset-password', ['token' => basename((string) parse_url($link, PHP_URL_PATH)), 'email' => $query['email'], 'password' => 'a new password', 'password_confirmation' => 'a new password'])->assertRedirect('/login');
        $this->post('/login', ['email' => 'sara@example.com', 'password' => 'a new password'])->assertRedirect('/dashboard');
    }

    public function test_the_doors_of_a_person_are_closed(): void
    {
        AccessToken::issue($this->sara, 'laptop');
        $this->delete("/people/{$this->sara->id}/doors")->assertSessionHasNoErrors();
        $this->assertSame(0, $this->sara->accessTokens()->count());
        $this->assertSame($this->sara->id, AuditEvent::firstWhere('action', AuditAction::DoorsClosed)->person_id);
    }

    public function test_an_account_is_deleted_and_its_projects_get_an_owner(): void
    {
        $id = $this->sara->id;
        $this->delete("/people/{$id}", ['confirmation' => 'nope'])->assertSessionHasErrors('confirmation');
        $this->delete("/people/{$id}", ['confirmation' => 'sara@example.com'])->assertSessionHasErrors('account');
        $this->assertNotNull(User::find($id));

        $this->delete("/people/{$id}", ['confirmation' => 'sara@example.com', 'successor' => $this->admin->id])->assertRedirect('/people');
        $this->assertNull(User::find($id));
        $this->assertSame(ProjectRole::Owner, $this->shop->roleOf($this->admin));
        $this->delete("/people/{$this->admin->id}", ['confirmation' => 'ada@example.com'])->assertForbidden();
    }

    public function test_a_name_leaves_the_log_with_the_account(): void
    {
        app(AuditLog::class)->record(AuditAction::Pushed, $this->sara, $this->shop, 'main');
        app(AuditLog::class)->record(AuditAction::MemberAdded, $this->admin, $this->shop, 'Sara: owner', person: $this->sara);

        $this->delete("/people/{$this->sara->id}", ['confirmation' => 'sara@example.com', 'successor' => $this->admin->id, 'erase' => true])->assertSessionHasNoErrors();

        $log = (string) json_encode(AuditEvent::all()->map->getAttributes());
        $this->assertStringNotContainsStringIgnoringCase('sara', $log);
        $this->assertStringContainsString('Deleted account', $log);
        $this->assertSame(1, AuditEvent::where('action', AuditAction::Pushed)->count());
    }

    public function test_everything_about_a_person_in_one_file(): void
    {
        AccessToken::issue($this->sara, 'laptop');
        app(AuditLog::class)->record(AuditAction::Pushed, $this->sara, $this->shop, 'main');

        $this->get("/people/{$this->sara->id}/export")->assertOk()->assertDownload('hub-sara.json');
        $data = json_decode($this->actingAs($this->sara)->withSession(['auth.password_confirmed_at' => time()])->get('/settings/profile/export')->assertOk()->streamedContent(), true);

        $this->assertSame(['sara@example.com', 'shop', 'laptop'], [$data['account']['email'], $data['projects'][0]['project'], $data['access_tokens'][0]['name']]);
        $this->assertContains('main', array_column($data['security_log'], 'subject'));
        $this->assertStringNotContainsString('token_hash', (string) json_encode($data));
        $this->assertStringNotContainsString($this->sara->password, (string) json_encode($data));
    }

    public function test_registration_is_opened_and_closed_from_the_browser(): void
    {
        config(['hub.registration' => false]);
        $this->assertFalse(PeopleSettings::current()->registration);

        $this->put('/people/settings', ['registration' => true, 'invitations' => 'owners', 'projects' => 'admins'])->assertSessionHasNoErrors();
        auth()->logout();
        $this->get('/register')->assertOk();
        $this->get('/login')->assertInertia(fn (Assert $page) => $page->where('canRegister', true));

        $this->actingAs($this->sara)->post('/projects', ['name' => 'Mine', 'stack' => 'other'])->assertForbidden();
        $this->get('/projects')->assertInertia(fn (Assert $page) => $page->where('may_create', false));
        $this->actingAs($this->admin)->post('/projects', ['name' => 'Mine', 'stack' => 'other'])->assertRedirect('/projects/mine');
    }

    public function test_somebody_who_is_needed_cannot_delete_their_own_account(): void
    {
        $this->actingAs($this->sara)->delete('/settings/profile', ['password' => 'password'])->assertSessionHasErrors('account');
        $this->assertAuthenticated();
        $this->shop->addMember($this->admin, ProjectRole::Owner);
        $this->delete('/settings/profile', ['password' => 'password'])->assertRedirect('/');
        $this->assertGuest();
    }
}
