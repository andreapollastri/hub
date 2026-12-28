<?php

namespace Tests\Feature\People;

use App\Enums\AuditAction;
use App\Enums\ProjectRole;
use App\Models\AuditEvent;
use App\Models\Invitation;
use App\Models\Project;
use App\Models\User;
use App\Notifications\Invited;
use App\Services\People\PeopleSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MembersTest extends TestCase
{
    use RefreshDatabase;

    private User $ada;

    private Project $shop;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        $this->ada = User::factory()->create(['name' => 'Ada', 'email' => 'ada@example.com']);
        $this->shop = Project::factory()->create(['name' => 'Shop', 'slug' => 'shop']);
        $this->shop->addMember($this->ada, ProjectRole::Owner);
        PeopleSettings::change(['registration' => false]);
        $this->actingAs($this->ada)->withSession(['auth.password_confirmed_at' => time()]);
    }

    public function test_an_owner_adds_somebody_who_has_an_account(): void
    {
        $sara = User::factory()->create(['email' => 'sara@example.com']);

        $this->post('/projects/shop/-/members', ['email' => 'Sara@Example.com', 'role' => 'developer'])->assertSessionHasErrors('email');
        $this->post('/projects/shop/-/members', ['email' => 'sara@example.com', 'role' => 'boss'])->assertSessionHasErrors('role');
        $this->post('/projects/shop/-/members', ['email' => 'sara@example.com', 'role' => 'developer'])->assertSessionHasNoErrors()->assertSessionMissing('secret_link');

        $this->assertSame(ProjectRole::Developer, $this->shop->roleOf($sara));
        $this->assertSame(0, Invitation::count());

        // She finds the line in her own activity, though somebody else did it
        $line = AuditEvent::latest('id')->firstWhere('action', AuditAction::MemberAdded);
        $this->assertSame([$sara->id, 'shop'], [$line->person_id, $line->about]);
        $this->actingAs($sara)->get('/settings/activity')->assertInertia(fn (Assert $page) => $page->has('events', 1)->where('events.0.actor', 'Ada'));
    }

    public function test_the_page_is_for_owners_and_administrators(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        $maintainer = User::factory()->create();
        $this->shop->addMember($maintainer, ProjectRole::Maintainer);

        $this->get('/projects/shop/-/members')->assertInertia(fn (Assert $page) => $page->component('projects/members')->has('members', 2)->where('may_invite', false)->has('known', 0));
        $this->actingAs($maintainer)->get('/projects/shop/-/members')->assertForbidden();
        $this->post('/projects/shop/-/members', ['email' => 'x@example.com', 'role' => 'owner'])->assertForbidden();
        $this->actingAs(User::factory()->create())->get('/projects/shop/-/members')->assertNotFound();

        // An administrator looks after the members and does not become one: the code stays closed
        $this->actingAs($admin)->get('/projects/shop/-/members')->assertOk()->assertInertia(fn (Assert $page) => $page->where('can.read', false)->where('can.own', true));
        $this->get('/projects/shop')->assertNotFound();
    }

    public function test_the_password_is_asked_again_before_the_door_opens(): void
    {
        $this->withSession(['auth.password_confirmed_at' => time() - 100000])->get('/projects/shop/-/members')->assertRedirect('/confirm-password');
        $this->post('/projects/shop/-/members', ['email' => 'x@example.com', 'role' => 'owner'])->assertRedirect('/confirm-password');
    }

    public function test_a_project_never_loses_its_last_owner(): void
    {
        $sara = User::factory()->create(['name' => 'Sara']);
        $this->shop->addMember($sara, ProjectRole::Developer);

        $this->put('/projects/shop/-/members/'.$this->ada->id, ['role' => 'developer'])->assertSessionHasErrors('role');
        $this->delete('/projects/shop/-/members/'.$this->ada->id)->assertSessionHasErrors('member');
        $this->delete('/projects/shop/-/membership')->assertSessionHasErrors('member');

        $this->put('/projects/shop/-/members/'.$sara->id, ['role' => 'owner'])->assertSessionHasNoErrors();
        $this->put('/projects/shop/-/members/'.$this->ada->id, ['role' => 'reporter'])->assertRedirect('/projects/shop');
        $this->assertSame(ProjectRole::Reporter, $this->shop->roleOf($this->ada));

        $this->delete('/projects/shop/-/membership')->assertRedirect('/projects');
        $this->assertNull($this->shop->roleOf($this->ada));
        $this->assertSame('Left (reporter)', AuditEvent::firstWhere('action', AuditAction::MemberRemoved)->subject);
    }

    public function test_a_suspended_owner_does_not_count(): void
    {
        $gone = User::factory()->create();
        $this->shop->addMember($gone, ProjectRole::Owner);
        $gone->forceFill(['suspended_at' => now()])->save();

        $this->delete('/projects/shop/-/membership')->assertSessionHasErrors('member');
    }

    public function test_an_invitation_is_for_whom_the_server_lets_invite(): void
    {
        $this->post('/projects/shop/-/members', ['email' => 'new@example.com', 'role' => 'developer'])->assertSessionHasErrors('email');
        $this->assertSame(0, Invitation::count());

        PeopleSettings::change(['invitations' => 'owners']);
        $this->post('/projects/shop/-/members', ['email' => 'new@example.com', 'role' => 'developer'])->assertSessionHasNoErrors();

        $link = session('secret_link');
        $this->assertStringContainsString('/invitation/', $link['link']);
        $this->get('/projects/shop/-/members')->assertInertia(fn (Assert $page) => $page->has('invitations', 1)->where('invitations.0.role', 'developer'));
        $this->assertStringNotContainsString(basename($link['link']), (string) json_encode(Invitation::sole()->getAttributes()));
        // The mailer of the tests is not a log: a message goes too
        Notification::assertSentTo(new AnonymousNotifiable, Invited::class);
    }

    public function test_two_projects_make_one_invitation(): void
    {
        PeopleSettings::change(['invitations' => 'owners']);
        $blog = Project::factory()->create(['slug' => 'blog']);
        $blog->addMember($this->ada, ProjectRole::Owner);

        $this->post('/projects/shop/-/members', ['email' => 'new@example.com', 'role' => 'developer']);
        $first = session('secret_link')['link'];
        $this->post('/projects/blog/-/members', ['email' => 'new@example.com', 'role' => 'owner']);
        $second = session('secret_link')['link'];

        auth()->logout();
        $this->get($first)->assertInertia(fn (Assert $page) => $page->where('invitation', null));
        $this->get($second)->assertInertia(fn (Assert $page) => $page->component('auth/invitation')->where('invitation.email', 'new@example.com')->where('invitation.by', 'Ada')->has('invitation.projects', 2));

        $this->post($second, ['name' => 'New', 'password' => 'a long password', 'password_confirmation' => 'other'])->assertSessionHasErrors('password');
        $this->post($second, ['name' => 'New', 'password' => 'a long password', 'password_confirmation' => 'a long password', 'email' => 'someone@else.com'])->assertRedirect('/dashboard');

        $new = User::firstWhere('email', 'new@example.com');
        $this->assertAuthenticatedAs($new);
        $this->assertSame([ProjectRole::Developer, ProjectRole::Owner], [$this->shop->roleOf($new), $blog->roleOf($new)]);
        $this->assertFalse($new->isAdmin());

        // Once
        auth()->logout();
        $this->post($second, ['name' => 'Two', 'password' => 'a long password', 'password_confirmation' => 'a long password'])->assertSessionHasErrors('name');
    }

    public function test_an_invitation_expires_is_renewed_and_is_withdrawn(): void
    {
        PeopleSettings::change(['invitations' => 'owners']);
        $this->post('/projects/shop/-/members', ['email' => 'new@example.com', 'role' => 'developer']);
        $old = session('secret_link')['link'];
        $this->travel(15)->days();
        $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
        $this->get($old)->assertInertia(fn (Assert $page) => $page->where('invitation', null));

        $id = Invitation::sole()->id;
        $this->post("/projects/shop/-/invitations/{$id}")->assertSessionHasNoErrors();
        $this->get(session('secret_link')['link'])->assertInertia(fn (Assert $page) => $page->where('invitation.email', 'new@example.com')->where('signed_in_as', 'ada@example.com'));

        $other = Project::factory()->create(['slug' => 'other']);
        $other->addMember($this->ada, ProjectRole::Owner);
        $this->delete("/projects/other/-/invitations/{$id}")->assertNotFound();
        $this->delete("/projects/shop/-/invitations/{$id}")->assertSessionHasNoErrors();
        $this->assertSame(0, Invitation::count());
    }

    public function test_somebody_with_an_account_accepts_with_it(): void
    {
        PeopleSettings::change(['invitations' => 'owners']);
        $this->post('/projects/shop/-/members', ['email' => 'work@example.com', 'role' => 'maintainer']);
        $link = session('secret_link')['link'];
        $sara = User::factory()->create(['email' => 'home@example.com']);

        $this->actingAs($sara)->post($link)->assertRedirect('/projects');
        $this->assertSame(ProjectRole::Maintainer, $this->shop->roleOf($sara));
        $this->assertSame(0, Invitation::count());
    }
}
