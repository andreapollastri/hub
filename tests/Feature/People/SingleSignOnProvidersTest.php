<?php

namespace Tests\Feature\People;

use App\Enums\AuditAction;
use App\Models\AuditEvent;
use App\Models\SsoIdentity;
use App\Models\SsoProvider;
use App\Models\User;
use App\Services\Sso\SsoSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeIdentityProvider;
use Tests\TestCase;

/** The page where administrators add the providers of single sign-on. */
class SingleSignOnProvidersTest extends TestCase
{
    use RefreshDatabase;

    private FakeIdentityProvider $idp;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->idp = FakeIdentityProvider::start();
        $this->admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()]);
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function form(array $changes = []): array
    {
        return [
            'preset' => 'checkin', 'name' => 'Checkin', 'issuer' => FakeIdentityProvider::ISSUER, 'client_id' => 'hub', 'client_secret' => 'provider-secret',
            'scopes' => 'openid profile email roles', 'email_claim' => 'email', 'enabled' => true, 'create_users' => true, 'allowed_domains' => '@Example.com; example.org',
            'default_role' => 'member', 'role_claim' => 'roles', 'role_map' => [['value' => 'admin', 'role' => 'admin']], ...$changes,
        ];
    }

    public function test_a_provider_is_added_and_asked_at_once(): void
    {
        $this->post('/single-sign-on', $this->form())->assertSessionHasNoErrors()->assertSessionHas('sso_tested', fn (array $tested) => $tested['works'] && $tested['slug'] === 'checkin');

        $provider = SsoProvider::sole();
        $this->assertSame(['checkin', 'provider-secret', ['example.com', 'example.org'], [['value' => 'admin', 'role' => 'admin']], true, false], [$provider->slug, $provider->secret(), $provider->allowed_domains, $provider->role_map, $provider->create_users, $provider->sync_roles]);
        $this->assertStringNotContainsString('provider-secret', (string) DB::table('sso_providers')->value('client_secret'));

        $page = $this->get('/single-sign-on')->assertInertia(fn (Assert $page) => $page
            ->component('server/single-sign-on')
            ->where('providers.0.callback_url', url('/auth/sso/checkin/callback'))
            ->where('providers.0.launch_url', url('/auth/sso/checkin'))
            ->where('providers.0.has_secret', true)
            ->where('callback_pattern', url('/auth/sso').'/{name}/callback')
            ->where('presets.0.id', 'checkin'));
        $this->assertStringNotContainsString('provider-secret', $page->getContent());
        $this->assertSame('Checkin added', AuditEvent::firstWhere('action', AuditAction::SsoChanged)->subject);

        // A second one with the same name gets its own address
        $this->post('/single-sign-on', $this->form());
        $this->assertSame(['checkin', 'checkin-2'], SsoProvider::pluck('slug')->all());
    }

    public function test_one_that_does_not_answer_is_saved_and_said(): void
    {
        $this->idp->discovery['issuer'] = 'https://another.example.test';
        $this->post('/single-sign-on', $this->form())->assertSessionHas('sso_tested', fn (array $tested) => ! $tested['works']);
        $this->idp->discovery['issuer'] = FakeIdentityProvider::ISSUER;
        $this->post('/single-sign-on/checkin/test')->assertSessionHas('sso_tested', fn (array $tested) => $tested['works']);
        $this->post('/single-sign-on/nobody/test')->assertNotFound();
    }

    public function test_the_secret_stays_when_it_is_not_written_and_never_goes_to_another_address(): void
    {
        $this->post('/single-sign-on', $this->form());
        $provider = SsoProvider::sole();

        $this->put("/single-sign-on/{$provider->id}", $this->form(['name' => 'Our Checkin', 'client_secret' => '']))->assertSessionHasNoErrors();
        $this->assertSame(['checkin', 'Our Checkin', 'provider-secret'], [$provider->fresh()->slug, $provider->fresh()->name, $provider->fresh()->secret()]);
        $this->assertSame('name', AuditEvent::where('action', AuditAction::SsoChanged)->latest('id')->first()->details['changed']);

        $this->put("/single-sign-on/{$provider->id}", $this->form(['issuer' => 'https://evil.example.test', 'client_secret' => '']))->assertSessionHasErrors('client_secret');
        $this->assertSame(FakeIdentityProvider::ISSUER, $provider->fresh()->issuer);
    }

    public function test_what_is_written_wrong_is_said(): void
    {
        foreach ([
            'issuer' => 'https://login.microsoftonline.com/{tenant-id}/v2.0',
            'allowed_domains' => 'example',
            'default_role' => 'owner',
            'scopes' => "openid\nemail",
            'preset' => 'facebook',
        ] as $field => $wrong) {
            $this->post('/single-sign-on', $this->form([$field => $wrong]))->assertSessionHasErrors($field);
        }

        $this->post('/single-sign-on', $this->form(['role_map' => [['value' => '', 'role' => 'admin']]]))->assertSessionHasErrors('role_map.0.value');
        $this->assertSame(0, SsoProvider::count());
    }

    public function test_the_last_provider_takes_single_sign_on_only_with_it(): void
    {
        $this->put('/single-sign-on/only', ['only' => true])->assertSessionHasErrors('only');
        $this->post('/single-sign-on', $this->form());
        $this->put('/single-sign-on/only', ['only' => true])->assertSessionHasNoErrors();
        $this->assertTrue(SsoSettings::only());

        $ada = User::factory()->create();
        SsoIdentity::create(['user_id' => $ada->id, 'provider' => 'checkin', 'subject' => 'x']);
        $this->delete('/single-sign-on/'.SsoProvider::sole()->id)->assertSessionHasNoErrors();
        $this->assertSame([false, 0, 0], [SsoSettings::only(), SsoProvider::count(), SsoIdentity::count()]);
        $this->assertNotNull($ada->fresh());
        $this->assertSame(['Checkin added', 'Single sign-on only: on', 'Checkin removed', 'Single sign-on only: off'], AuditEvent::where('action', AuditAction::SsoChanged)->orderBy('id')->pluck('subject')->all());

        $this->post('/single-sign-on', $this->form());
        $this->put('/single-sign-on/only', ['only' => true]);
        $this->put('/single-sign-on/'.SsoProvider::sole()->id, $this->form(['enabled' => false]));
        $this->assertFalse(SsoSettings::only());
    }

    public function test_people_show_who_signs_in_with_it(): void
    {
        $this->post('/single-sign-on', $this->form());
        $ada = User::factory()->create(['name' => 'Ada', 'has_password' => false]);
        SsoIdentity::create(['user_id' => $ada->id, 'provider' => 'checkin', 'subject' => 'x', 'email' => 'ada@example.com']);

        $this->get('/people')->assertInertia(fn (Assert $page) => $page->where('providers', ['checkin' => 'Checkin'])->where('people.0.sign_on', ['checkin'])->where('people.0.password', false));
        $this->get("/people/{$ada->id}")->assertInertia(fn (Assert $page) => $page->where('person.identities.0.name', 'Checkin')->where('passwords', true));
        $this->put('/single-sign-on/only', ['only' => true]);
        $this->get("/people/{$ada->id}")->assertInertia(fn (Assert $page) => $page->where('passwords', false));
    }

    public function test_only_administrators_who_confirm_it_is_them_get_there(): void
    {
        $this->withSession(['auth.password_confirmed_at' => 0])->get('/single-sign-on')->assertRedirect('/confirm-password');
        $this->actingAs(User::factory()->create())->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/single-sign-on')->assertForbidden();
        $this->post('/single-sign-on', $this->form())->assertForbidden();
        $this->put('/single-sign-on/only', ['only' => false])->assertForbidden();
        $this->assertSame(0, SsoProvider::count());
    }
}
