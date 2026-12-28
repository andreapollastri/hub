<?php

namespace Tests\Feature\Api;

use App\Enums\AuditAction;
use App\Enums\ProjectRole;
use App\Enums\TokenAccess;
use App\Models\AccessToken;
use App\Models\AuditEvent;
use App\Models\Invitation;
use App\Models\Project;
use App\Models\Repository;
use App\Models\Secret;
use App\Models\User;
use App\Services\People\PeopleSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\WithApi;
use Tests\Concerns\WithBranches;
use Tests\TestCase;

class ProjectsAndPeopleTest extends TestCase
{
    use RefreshDatabase, WithApi, WithBranches;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->setUpBranches();
        $this->admin = User::factory()->create(['name' => 'Admin']);
        $this->admin->forceFill(['is_admin' => true])->save();
    }

    /** The routes of the API with this in their middleware, as method and address. */
    private function routesWith(string $middleware): array
    {
        return collect(app('router')->getRoutes()->getRoutes())->filter(fn (Route $route) => str_starts_with($route->uri(), 'api/v1/') && in_array($middleware, $route->gatherMiddleware(), true))
            ->map(fn (Route $route) => $route->methods()[0].' '.str_replace(['api/v1/', '{project}', '{repository}', '{user}', '{invitation}', '{server}', '{rule}'], ['', 'shop', 'api', (string) $this->developer->id, '1', '1', '1'], $route->uri()))->values()->all();
    }

    public function test_a_token_for_everyday_work_does_nothing_careful(): void
    {
        $this->project->addMember($this->admin, ProjectRole::Owner);
        $routes = $this->routesWith('App\Http\Middleware\RequireFullToken');
        $this->assertGreaterThan(35, count($routes));

        foreach ($routes as $route) {
            [$method, $path] = explode(' ', $route);
            $this->api($this->admin, $method, $path)->assertForbidden()->assertJsonPath('message', 'This token is for everyday work. Create one for "Everything" at '.route('tokens.index'));
            // What does not exist answers the same
            $this->api($this->admin, $method, str_replace(['/shop', '/api'], ['/nope', '/nope'], $path))->assertForbidden();
        }

        $this->api($this->admin, 'GET', 'user')->assertJsonPath('data.administrator', false);
        $this->fullApi($this->admin, 'GET', 'user')->assertJsonPath('data.administrator', true)->assertJsonPath('data.id', $this->admin->id);
        $this->assertTrue($this->project->exists());
    }

    public function test_the_whole_server_is_for_administrators(): void
    {
        foreach ($this->routesWith('App\Http\Middleware\RequireAdmin') as $route) {
            [$method, $path] = explode(' ', $route);
            $this->fullApi($this->owner, $method, $path)->assertForbidden()->assertJsonPath('message', 'This is for administrators.');
        }

        // A token for one project administers nothing else, whoever has it
        $token = AccessToken::issue($this->admin, 'one', null, TokenAccess::Full, $this->project)[1];
        $this->withToken($token)->getJson('/api/v1/server')->assertForbidden();
    }

    public function test_the_owners_change_a_project_and_delete_it(): void
    {
        $this->fullApi($this->maintainer, 'PUT', 'projects/shop', ['name' => 'Mine'])->assertForbidden();
        $this->fullApi(User::factory()->create(), 'PUT', 'projects/shop', ['name' => 'Mine'])->assertNotFound();

        $this->fullApi($this->owner, 'PUT', 'projects/shop', ['name' => 'The shop', 'description' => 'What we sell'])->assertOk()
            ->assertJsonPath('data.name', 'The shop')->assertJsonPath('data.slug', 'shop')->assertJsonPath('data.role', 'owner');
        $this->fullApi($this->owner, 'PUT', 'projects/shop', ['description' => null])->assertJsonPath('data.description', null)->assertJsonPath('data.name', 'The shop');
        $this->fullApi($this->owner, 'PUT', 'projects/shop', ['slug' => 'Not This'])->assertJsonValidationErrors('slug');
        $this->fullApi($this->owner, 'PUT', 'projects/shop', ['slug' => 'store'])->assertJsonPath('data.slug', 'store');
        // The old address still opens it
        $this->api($this->reporter, 'GET', 'projects/shop')->assertOk()->assertJsonPath('data.slug', 'store')->assertJsonPath('data.can.write', false);

        $this->fullApi($this->owner, 'DELETE', 'projects/store')->assertJsonValidationErrors('confirmation');
        $this->fullApi($this->owner, 'DELETE', 'projects/store?confirmation=store')->assertNoContent();
        $this->assertDatabaseCount('projects', 0);
    }

    public function test_a_repository_is_changed_moved_and_deleted(): void
    {
        $this->commit('develop', 'a.php', "<?php\n", 'A branch');
        $this->fullApi($this->maintainer, 'PUT', 'repositories/shop/api', ['default_branch' => 'develop', 'description' => 'Orders'])->assertOk()
            ->assertJsonPath('data.default_branch', 'develop')->assertJsonPath('data.description', 'Orders')->assertJsonPath('data.role', 'maintainer');
        $this->fullApi($this->maintainer, 'PUT', 'repositories/shop/api', ['name' => 'orders'])->assertForbidden();
        $this->fullApi($this->developer, 'PUT', 'repositories/shop/api', ['description' => 'x'])->assertForbidden();

        $other = Project::factory()->create(['slug' => 'library']);
        $this->fullApi($this->owner, 'POST', 'repositories/shop/api/move', ['project' => 'library'])->assertJsonValidationErrors('project');
        $other->addMember($this->owner, ProjectRole::Maintainer);
        $this->fullApi($this->owner, 'POST', 'repositories/shop/api/move', ['project' => 'library'])->assertOk()->assertJsonPath('data.full_name', 'library/api')->assertJsonPath('data.role', 'maintainer');

        $this->fullApi($this->owner, 'DELETE', 'repositories/library/api?confirmation=api')->assertForbidden();
        // An administrator looks after what they cannot read
        $this->fullApi($this->admin, 'GET', 'repositories/library/api')->assertOk()->assertJsonPath('data.role', null)->assertJsonPath('data.can.write', false);
        $this->fullApi($this->admin, 'GET', 'repositories/library/api/contents')->assertNotFound();
        $this->fullApi($this->admin, 'DELETE', 'repositories/library/api?confirmation=api')->assertNoContent();
        $this->assertSame(0, Repository::count());
    }

    public function test_members_see_each_other_and_owners_decide_who_they_are(): void
    {
        $this->api($this->reporter, 'GET', 'projects/shop/members')->assertOk()->assertJsonCount(4, 'data')->assertJsonPath('data.0.role', 'developer')->assertJsonPath('data.0.email', $this->developer->email);
        $this->fullApi($this->maintainer, 'POST', 'projects/shop/members', ['email' => 'new@example.test', 'role' => 'owner'])->assertForbidden();

        $sara = User::factory()->create(['name' => 'Sara', 'email' => 'sara@example.test']);
        $this->fullApi($this->owner, 'POST', 'projects/shop/members', ['email' => 'Sara@example.test', 'role' => 'reporter'])->assertCreated()->assertJsonPath('data.person.name', 'Sara')->assertJsonPath('data.invitation', null);
        $this->fullApi($this->owner, 'PUT', 'projects/shop/members/'.$sara->id, ['role' => 'developer'])->assertOk()->assertJsonPath('data.role', 'developer');
        $this->fullApi($this->owner, 'PUT', 'projects/shop/members/'.$this->admin->id, ['role' => 'owner'])->assertNotFound();
        $this->fullApi($this->owner, 'PUT', 'projects/shop/members/'.$this->owner->id, ['role' => 'reporter'])->assertUnprocessable();
        $this->fullApi($sara, 'DELETE', 'projects/shop/members/'.$this->reporter->id)->assertForbidden();
        // Everybody can go away by themselves
        $this->fullApi($sara, 'DELETE', 'projects/shop/members/'.$sara->id)->assertNoContent();
        $this->assertNull($this->project->roleOf($sara));
    }

    public function test_who_has_no_account_is_invited(): void
    {
        PeopleSettings::change(['registration' => false, 'invitations' => PeopleSettings::ADMINS]);
        $this->fullApi($this->owner, 'POST', 'projects/shop/members', ['email' => 'new@example.test', 'role' => 'developer'])->assertJsonValidationErrors('email');
        PeopleSettings::change(['invitations' => PeopleSettings::OWNERS]);

        $link = $this->fullApi($this->owner, 'POST', 'projects/shop/members', ['email' => 'new@example.test', 'role' => 'developer'])->assertCreated()->assertJsonPath('data.person', null)->json('data.invitation.link');
        $this->get($link)->assertOk();

        $id = $this->fullApi($this->owner, 'GET', 'projects/shop/invitations')->assertJsonPath('data.0.email', 'new@example.test')->assertJsonPath('data.0.role', 'developer')->json('data.0.id');
        $again = $this->fullApi($this->owner, 'POST', 'projects/shop/invitations/'.$id)->assertCreated()->json('data.invitation.link');
        $this->assertNotSame($link, $again);
        $this->fullApi($this->owner, 'DELETE', 'projects/shop/invitations/'.$id)->assertNoContent();
        $this->assertSame(0, Invitation::count());
    }

    public function test_the_value_of_a_secret_goes_in_and_never_comes_out(): void
    {
        $this->api($this->developer, 'PUT', 'projects/shop/secrets/STRIPE_KEY', ['value' => 'x'])->assertForbidden();
        $this->api($this->maintainer, 'PUT', 'projects/shop/secrets/stripe-key', ['value' => 'x'])->assertJsonValidationErrors('name');
        $this->api($this->maintainer, 'PUT', 'projects/shop/secrets/PATH', ['value' => 'x'])->assertJsonValidationErrors('name');
        $this->api($this->maintainer, 'PUT', 'projects/shop/secrets/STRIPE_KEY', ['value' => 'very-secret'])->assertOk()->assertJsonPath('data.updated_by', 'Maintainer')->assertDontSee('very-secret');
        $this->api($this->maintainer, 'PUT', 'projects/shop/secrets/STRIPE_KEY', ['value' => 'another'])->assertOk();
        $this->api($this->maintainer, 'GET', 'projects/shop/secrets')->assertJsonCount(1, 'data')->assertDontSee('another');
        $this->assertSame('another', Secret::sole()->value);

        $this->api($this->maintainer, 'DELETE', 'projects/shop/secrets/STRIPE_KEY')->assertNoContent();
        $this->api($this->maintainer, 'DELETE', 'projects/shop/secrets/STRIPE_KEY')->assertNotFound();
    }

    public function test_the_security_log_of_a_project_is_for_its_owners(): void
    {
        $this->api($this->maintainer, 'PUT', 'projects/shop/secrets/A', ['value' => 'x'])->assertOk();
        $this->api($this->maintainer, 'GET', 'projects/shop/audit')->assertForbidden();
        $this->api($this->owner, 'GET', 'projects/shop/audit?action=secret.set')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.person', 'Maintainer')->assertJsonPath('data.0.subject', 'A')->assertJsonPath('data.0.door', 'api');
        $this->api($this->owner, 'GET', 'projects/shop/audit?action=nonsense')->assertJsonValidationErrors('action');
    }

    public function test_what_a_person_gets_emails_about(): void
    {
        $this->api($this->developer, 'PUT', 'user/notifications', ['topics' => ['reviews']])->assertOk();
        $answer = $this->api($this->developer->refresh(), 'GET', 'user/notifications')->json('data');
        $this->assertSame(['reviews'], array_column(array_filter($answer['topics'], fn (array $topic) => $topic['on']), 'value'));
        // The projects were not named, so they stay as they were
        $this->assertTrue($answer['projects'][0]['on']);
        $this->api($this->developer, 'PUT', 'user/notifications', ['projects' => []])->assertJsonPath('data.projects.0.on', false);
        $this->api($this->developer, 'PUT', 'user/notifications', ['topics' => ['gossip']])->assertJsonValidationErrors('topics.0');
    }

    public function test_an_administrator_looks_after_people(): void
    {
        $this->fullApi($this->admin, 'GET', 'server/people?email='.$this->developer->email)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.projects.0.slug', 'shop')->assertJsonPath('data.0.projects.0.role', 'developer');
        $id = $this->developer->id;

        $this->fullApi($this->admin, 'PUT', "server/people/$id", ['name' => 'Dev'])->assertOk()->assertJsonPath('data.name', 'Dev')->assertJsonPath('data.email', $this->developer->email)->assertJsonPath('data.admin', false);
        $this->fullApi($this->admin, 'PUT', "server/people/$id", ['email' => $this->owner->email])->assertJsonValidationErrors('email');
        $this->fullApi($this->admin, 'PUT', "server/people/$id", ['admin' => true])->assertJsonPath('data.admin', true);
        $this->fullApi($this->admin, 'PUT', "server/people/$id", ['admin' => false, 'suspended' => true])->assertJsonPath('data.admin', false);
        $this->assertTrue($this->developer->refresh()->isSuspended());
        $this->api($this->developer, 'GET', 'user')->assertUnauthorized();
        $this->fullApi($this->admin, 'PUT', "server/people/$id", ['suspended' => false])->assertJsonPath('data.suspended_at', null);

        $this->fullApi($this->admin, 'PUT', "server/people/$id/projects/shop", ['role' => 'maintainer'])->assertOk()->assertJsonPath('data.projects.0.role', 'maintainer');
        $this->fullApi($this->admin, 'DELETE', "server/people/$id/projects/shop")->assertNoContent();
        $this->fullApi($this->admin, 'DELETE', "server/people/$id/projects/shop")->assertNotFound();
        $this->fullApi($this->admin, 'GET', "server/people/$id/export")->assertOk()->assertJsonPath('data.account.name', 'Dev');
        $this->fullApi($this->admin, 'DELETE', "server/people/$id/doors")->assertNoContent();
        $this->assertSame(0, $this->developer->accessTokens()->count());

        $this->fullApi($this->admin, 'DELETE', "server/people/$id", ['confirmation' => 'yes'])->assertJsonValidationErrors('confirmation');
        $this->fullApi($this->admin, 'DELETE', "server/people/$id", ['confirmation' => $this->developer->email])->assertNoContent();
        $this->assertNull(User::find($id));
        $this->fullApi($this->admin, 'DELETE', 'server/people/'.$this->admin->id, ['confirmation' => $this->admin->email])->assertForbidden();
        $this->assertTrue(AuditEvent::where('action', AuditAction::DataExported)->where('door', 'api')->exists());
    }

    public function test_an_administrator_invites_and_makes_the_rules(): void
    {
        $this->fullApi($this->admin, 'POST', 'server/invitations', ['email' => 'New@example.test', 'projects' => ['shop' => 'developer', 'nope' => 'owner']])->assertJsonValidationErrors('projects');
        $this->fullApi($this->admin, 'POST', 'server/invitations', ['email' => 'New@example.test', 'name' => 'New', 'projects' => ['shop' => 'developer']])->assertCreated()->assertJsonPath('data.invitation.email', 'new@example.test');
        $id = $this->fullApi($this->admin, 'GET', 'server/invitations')->assertJsonPath('data.0.projects.0.role', 'developer')->json('data.0.id');
        $this->fullApi($this->admin, 'POST', "server/invitations/$id")->assertCreated();
        $this->fullApi($this->admin, 'DELETE', "server/invitations/$id")->assertNoContent();
        $this->fullApi($this->admin, 'POST', 'server/invitations', ['email' => 'alone@example.test'])->assertCreated();

        $this->fullApi($this->admin, 'PUT', 'server/people/settings', ['projects' => 'admins'])->assertOk()->assertJsonPath('data.projects', 'admins')->assertJsonPath('data.invitations', 'admins');
        $this->api($this->owner, 'POST', 'projects', ['name' => 'Another', 'stack' => 'laravel'])->assertForbidden();
        // To create a project an administrator needs no careful token
        $this->api($this->admin, 'POST', 'projects', ['name' => 'Another', 'stack' => 'laravel'])->assertCreated();
        $this->fullApi($this->admin, 'GET', 'server/projects')->assertJsonCount(2, 'data')->assertJsonPath('data.0.role', 'owner')->assertJsonPath('data.1.role', null);
    }
}
