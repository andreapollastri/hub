<?php

namespace Tests\Feature\Auth;

use App\Enums\AuditAction;
use App\Enums\ProjectRole;
use App\Models\AuditEvent;
use App\Models\Invitation;
use App\Models\Project;
use App\Models\SsoIdentity;
use App\Models\SsoProvider;
use App\Models\User;
use App\Services\People\Invitations;
use App\Services\Security\TwoFactor;
use App\Services\Sso\SsoSettings;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Passkeys\Events\PasskeyVerified;
use Laravel\Passkeys\Passkeys;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\FakeIdentityProvider;
use Tests\TestCase;

/**
 * Signing in through an OpenID Connect provider, against one that enforces
 * PKCE and signs its tokens with a real key.
 */
class SingleSignOnTest extends TestCase
{
    use RefreshDatabase;

    private FakeIdentityProvider $idp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->idp = FakeIdentityProvider::start();
    }

    /** @param array<string, mixed> $attributes */
    private function provider(array $attributes = []): SsoProvider
    {
        return SsoProvider::create(['slug' => 'acme', 'name' => 'Acme ID', 'issuer' => FakeIdentityProvider::ISSUER, 'client_id' => 'hub', 'client_secret' => 'provider-secret', ...$attributes]);
    }

    /** Leave for the provider, as the browser does. */
    private function leave(string $query = ''): string
    {
        $url = (string) $this->get('/auth/sso/acme'.$query)->assertRedirectContains(FakeIdentityProvider::ISSUER.'/authorize')->headers->get('Location');
        $this->idp->receive($url);

        return $url;
    }

    private function comeBack(): TestResponse
    {
        return $this->get('/auth/sso/acme/callback?'.http_build_query(['code' => 'code-1', 'state' => $this->idp->state()]));
    }

    private function signIn(string $query = ''): TestResponse
    {
        $this->leave($query);

        return $this->comeBack();
    }

    private function assertRefused(TestResponse $response, string $reason): void
    {
        $response->assertRedirect('/login')->assertSessionHasErrors('sso');
        $this->assertGuest();
        $this->assertContains('Acme ID: '.$reason, AuditEvent::where('action', AuditAction::SignInFailed)->pluck('subject')->all());
    }

    public function test_the_browser_leaves_with_pkce_a_state_and_a_nonce(): void
    {
        $provider = $this->provider(['scopes' => 'email groups']);
        $query = $this->idp->receive($this->leave());

        $this->assertSame(['code', 'hub', $provider->callbackUrl(), 'openid email groups', 'S256'], [$query['response_type'], $query['client_id'], $query['redirect_uri'], $query['scope'], $query['code_challenge_method']]);
        $this->assertStringEndsWith('/auth/sso/acme/callback', $query['redirect_uri']);
        $this->assertSame([43, 48, 48], [strlen($query['code_challenge']), strlen($query['state']), strlen($query['nonce'])]);
        $this->assertNotSame($query['state'], $query['nonce']);
        $this->assertArrayNotHasKey('prompt', $query);
    }

    public function test_the_sign_in_page_has_a_button_for_the_providers_that_are_on(): void
    {
        $this->provider();
        SsoProvider::create(['slug' => 'old', 'name' => 'Old', 'issuer' => 'https://old.example.test', 'client_id' => 'x', 'enabled' => false]);

        $this->get('/login')->assertInertia(fn (Assert $page) => $page->component('auth/login')->where('providers', [['slug' => 'acme', 'name' => 'Acme ID']])->where('passwords', true));
        $this->get('/auth/sso/old')->assertNotFound();
        $this->get('/auth/sso/unknown/callback')->assertNotFound();
    }

    public function test_an_account_is_found_by_its_address_once_and_then_by_the_person(): void
    {
        $ada = User::factory()->create(['email' => 'ada@example.com']);
        $grace = User::factory()->create(['email' => 'grace@example.com']);
        $provider = $this->provider();

        $this->signIn()->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($ada);
        $identity = SsoIdentity::sole();
        $this->assertSame([$ada->id, 'acme', 'subject-ada', 'ada@example.com'], [$identity->user_id, $identity->provider, $identity->subject, $identity->email]);
        $this->assertSame(['authorization_code', 'code-1', 'provider-secret', $provider->callbackUrl()], array_map(fn (string $key) => $this->idp->tokenRequests[0][$key], ['grant_type', 'code', 'client_secret', 'redirect_uri']));
        $this->assertSame(['Acme ID', 'Acme ID'], [AuditEvent::firstWhere('action', AuditAction::SsoLinked)->subject, AuditEvent::firstWhere('action', AuditAction::SignedIn)->subject]);

        // The provider now says the address of somebody else about the same person
        $this->post('/logout')->assertRedirect('/');
        $this->idp->person['email'] = $grace->email;
        $this->signIn();
        $this->assertAuthenticatedAs($ada);
        $this->assertSame(1, SsoIdentity::count());
        $this->assertSame('ada@example.com', $ada->fresh()->email);
    }

    public function test_an_address_that_passed_to_somebody_else_does_not_open_the_account(): void
    {
        $ada = User::factory()->create(['email' => 'ada@example.com']);
        $this->provider(['create_users' => true]);
        $this->signIn();
        $this->post('/logout');

        $this->idp->person = ['sub' => 'another-ada', 'email' => 'ada@example.com', 'email_verified' => true];
        $this->assertRefused($this->signIn(), 'address of another person');

        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])->delete("/people/{$ada->id}/sign-on/".SsoIdentity::sole()->id)->assertSessionHasNoErrors();
        $this->assertSame($ada->id, AuditEvent::firstWhere('action', AuditAction::SsoUnlinked)->person_id);
        $this->post('/logout');
        $this->signIn();
        $this->assertAuthenticatedAs($ada);
    }

    public function test_an_address_the_provider_did_not_check_finds_nobody_unless_it_is_trusted(): void
    {
        $ada = User::factory()->create(['email' => 'ada@example.com']);
        $provider = $this->provider();
        $this->idp->person['email_verified'] = false;
        $this->assertRefused($this->signIn(), 'no verified address');
        $this->assertSame(0, SsoIdentity::count());

        $provider->update(['trust_email' => true]);
        $this->signIn();
        $this->assertAuthenticatedAs($ada);
    }

    /** Whoever writes the address of somebody else on their own account would share it with them. */
    public function test_an_address_that_only_its_person_wrote_finds_no_account(): void
    {
        $mallory = User::factory()->create(['email' => 'mallory@example.com']);
        $this->provider(['sync_roles' => true, 'role_claim' => 'roles', 'role_map' => [['value' => 'boss', 'role' => 'admin']]]);
        $this->idp->person['roles'] = ['boss'];

        $this->actingAs($mallory)->withSession(['auth.password_confirmed_at' => time()])->patch('/settings/profile', ['name' => 'Mallory', 'email' => 'ada@example.com'])->assertSessionHasNoErrors();
        $this->post('/logout');
        $this->assertRefused($this->signIn(), 'address nobody confirmed');
        $this->assertFalse($mallory->fresh()->isAdmin());

        // An administrator who saves the address says that it is theirs
        $this->actingAs(User::factory()->create(['is_admin' => true]))->withSession(['auth.password_confirmed_at' => time()]);
        $this->get("/people/{$mallory->id}")->assertInertia(fn (Assert $page) => $page->where('person.address_confirmed', false)->where('sign_on', true));
        $this->put("/people/{$mallory->id}", ['name' => 'Ada', 'email' => 'ada@example.com'])->assertSessionHasNoErrors();
        $this->post('/logout');
        $this->signIn();
        $this->assertAuthenticatedAs($mallory);
    }

    public function test_somebody_signed_in_connects_their_account(): void
    {
        $ada = User::factory()->unverified()->create(['email' => 'ada@example.com']);
        $this->provider();
        $this->actingAs($ada)->withSession(['auth.password_confirmed_at' => time()]);

        $this->get('/settings/security')->assertInertia(fn (Assert $page) => $page->where('sign_on', ['identities' => [], 'providers' => [['slug' => 'acme', 'name' => 'Acme ID']]]));
        $this->signIn('?connect=1')->assertRedirect('/settings/security');
        $this->assertNotNull($ada->fresh()->email_verified_at);
        $this->get('/settings/security')->assertInertia(fn (Assert $page) => $page->where('sign_on.identities.0.name', 'Acme ID')->where('sign_on.identities.0.email', 'ada@example.com'));

        $other = SsoIdentity::create(['user_id' => User::factory()->create()->id, 'provider' => 'acme', 'subject' => 'x']);
        $this->delete('/settings/sign-on/'.$other->id)->assertNotFound();
        $this->delete('/settings/sign-on/'.$ada->ssoIdentities()->sole()->id)->assertSessionHasNoErrors();
        $this->assertSame(0, $ada->ssoIdentities()->count());
    }

    public function test_who_has_no_account_gets_one_only_when_the_provider_is_set_up_for_it(): void
    {
        $provider = $this->provider();
        $this->assertRefused($this->signIn(), 'no account');
        $this->assertSame(0, User::count());

        $provider->update(['create_users' => true]);
        $this->signIn()->assertRedirect('/dashboard');
        $ada = User::sole();
        $this->assertAuthenticatedAs($ada);
        $this->assertSame(['Ada Lovelace', 'ada@example.com', false, false], [$ada->name, $ada->email, $ada->isAdmin(), $ada->has_password]);
        $this->assertNotNull($ada->email_verified_at);
        $this->assertSame('With Acme ID', AuditEvent::firstWhere('action', AuditAction::Registered)->subject);
        $this->get('/people')->assertForbidden();
    }

    public function test_an_invitation_opens_the_door_and_gives_its_projects(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $shop = Project::factory()->create(['slug' => 'shop']);
        app(Invitations::class)->bring('ada@example.com', null, [$shop->id => ProjectRole::Developer], $admin);
        $this->provider();

        $this->signIn();
        $ada = User::firstWhere('email', 'ada@example.com');
        $this->assertAuthenticatedAs($ada);
        $this->assertSame(ProjectRole::Developer, $shop->roleOf($ada));
        $this->assertSame(0, Invitation::count());
    }

    public function test_the_link_of_an_invitation_is_good_with_another_address(): void
    {
        $shop = Project::factory()->create(['slug' => 'shop']);
        $link = app(Invitations::class)->bring('ada@home.example', null, [$shop->id => ProjectRole::Reporter], User::factory()->create(['is_admin' => true]))['link'];
        $token = basename($link);
        $this->provider();

        $this->get($link)->assertInertia(fn (Assert $page) => $page->where('providers.0.slug', 'acme')->where('passwords', true));
        $this->signIn('?invitation='.$token);
        $this->assertSame('ada@example.com', auth()->user()->email);
        $this->assertSame(ProjectRole::Reporter, $shop->roleOf(auth()->user()));
        $this->assertSame(0, Invitation::count());

        $this->post('/logout');
        $this->idp->person = ['sub' => 'grace', 'email' => 'grace@example.com', 'email_verified' => true];
        $this->assertRefused($this->signIn('?invitation='.$token), 'no account');
    }

    public function test_only_the_domains_of_the_list_get_in(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);
        $this->provider(['create_users' => true, 'allowed_domains' => ['acme.test', 'Acme.org']]);
        $this->assertRefused($this->signIn(), 'address not allowed');

        $this->idp->person = ['sub' => 'subject-grace', 'email' => 'Grace@ACME.org', 'email_verified' => true, 'name' => 'Grace'];
        $this->signIn();
        $this->assertSame('grace@acme.org', auth()->user()->email);
    }

    public function test_the_first_rule_that_matches_says_who_is_an_administrator(): void
    {
        $this->idp->person['realm_access'] = ['roles' => ['staff', 'hub-admins']];
        $this->provider(['create_users' => true, 'role_claim' => 'realm_access.roles', 'role_map' => [['value' => 'hub-admins', 'role' => 'admin'], ['value' => 'staff', 'role' => 'member']]]);
        $this->signIn();
        $this->assertTrue(auth()->user()->isAdmin());
        $this->assertSame('Acme ID', AuditEvent::firstWhere('action', AuditAction::AdminGranted)->subject);
    }

    public function test_the_right_follows_the_provider_but_the_only_administrator_keeps_it(): void
    {
        $ada = User::factory()->create(['is_admin' => true, 'email' => 'ada@example.com']);
        User::factory()->create(['is_admin' => true, 'suspended_at' => now()]);
        $this->provider(['sync_roles' => true, 'role_claim' => 'roles', 'role_map' => [['value' => 'admin', 'role' => 'admin'], ['value' => 'member', 'role' => 'member']]]);
        $this->idp->person['roles'] = ['member'];

        $this->signIn()->assertRedirect('/dashboard');
        $this->assertTrue($ada->fresh()->isAdmin());
        $this->post('/logout');

        User::factory()->create(['is_admin' => true]);
        $this->signIn();
        $this->assertFalse($ada->fresh()->isAdmin());
        $this->post('/logout');

        // No rule for it: what they are stays
        $this->idp->person['roles'] = ['everyone'];
        $this->signIn();
        $this->assertFalse($ada->fresh()->isAdmin());
        $this->post('/logout');

        $this->idp->person['roles'] = ['admin'];
        $this->signIn();
        $this->assertTrue($ada->fresh()->isAdmin());
    }

    public function test_a_suspended_account_stays_closed(): void
    {
        User::factory()->create(['email' => 'ada@example.com', 'suspended_at' => now()]);
        $this->provider();
        $this->assertRefused($this->signIn(), 'suspended account');
        $this->assertSame(0, SsoIdentity::count());
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function forgedTokens(): array
    {
        return [
            'for another sign-in' => ['nonce', 'nonce'],
            'for another application' => ['audience', 'audience'],
            'for several applications without naming Hub' => ['audiences', 'audience'],
            'asked by another application' => ['azp', 'audience'],
            'of another issuer' => ['issuer', 'issuer'],
            'expired' => ['expired', 'signature-or-time'],
            'without an end' => ['no-expiry', 'no-expiry'],
            'signed with a key nobody published' => ['other-key', 'unknown-key'],
            'signed with another key under a published name' => ['wrong-signature', 'signature-or-time'],
            'not signed' => ['none', 'algorithm'],
            'signed with the public key as a password' => ['hmac', 'algorithm'],
            'about nobody' => ['no-subject', 'subject'],
            'not a token' => ['garbage', 'malformed'],
        ];
    }

    #[DataProvider('forgedTokens')]
    public function test_a_token_that_is_not_right_signs_nobody_in(string $forgery, string $reason): void
    {
        User::factory()->create(['email' => 'ada@example.com']);
        $this->provider();
        $this->leave();
        $encode = fn (array $part) => JWT::urlsafeB64Encode((string) json_encode($part));

        match ($forgery) {
            'nonce' => $this->idp->tamper = ['nonce' => 'another'],
            'audience' => $this->idp->tamper = ['aud' => 'another'],
            'audiences' => $this->idp->tamper = ['aud' => ['hub', 'another']],
            'azp' => $this->idp->tamper = ['azp' => 'another'],
            'issuer' => $this->idp->tamper = ['iss' => 'https://evil.example.test'],
            'expired' => $this->idp->tamper = ['iat' => time() - 7200, 'exp' => time() - 3600],
            'no-expiry' => $this->idp->tamper = ['exp' => null],
            'other-key' => $this->idp->signWithKeyId = 'key-unknown',
            'wrong-signature' => $this->idp->forgedIdToken = (function () use ($encode) {
                $this->idp->signWithKeyId = 'key-of-the-attacker';
                [, $payload, $signature] = explode('.', $this->idp->idToken());

                return $encode(['typ' => 'JWT', 'alg' => 'RS256', 'kid' => 'key-1']).".{$payload}.{$signature}";
            })(),
            'none' => $this->idp->forgedIdToken = $encode(['alg' => 'none', 'typ' => 'JWT']).'.'.$encode($this->idp->claims()).'.',
            'hmac' => $this->idp->forgedIdToken = JWT::encode($this->idp->claims(), $this->idp->publicKeyPem(), 'HS256', 'key-1'),
            'no-subject' => $this->idp->tamper = ['sub' => null],
            'garbage' => $this->idp->forgedIdToken = 'not-a-token',
        };

        $this->assertRefused($this->comeBack(), 'id-token:'.$reason);
        $this->assertSame(0, SsoIdentity::count());
    }

    public function test_a_token_for_several_applications_is_good_when_hub_asked_for_it(): void
    {
        $ada = User::factory()->create(['email' => 'ada@example.com']);
        $this->provider();
        $this->idp->tamper = ['aud' => ['hub', 'another'], 'azp' => 'hub'];
        $this->signIn();
        $this->assertAuthenticatedAs($ada);
    }

    public function test_a_way_back_that_did_not_start_here_or_is_old_or_used_is_refused(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);
        $this->provider();
        $reason = 'expired, or from another browser';

        $this->assertRefused($this->get('/auth/sso/acme/callback?code=code-1&state=made-up'), $reason);
        $this->leave();
        $this->assertRefused($this->get('/auth/sso/acme/callback?code=code-1&state[]=x'), $reason);
        // It is spent, also for the right state
        $this->assertRefused($this->comeBack(), $reason);

        $this->leave();
        $this->travel(11)->minutes();
        $this->assertRefused($this->comeBack(), $reason);
        $this->assertSame([], $this->idp->tokenRequests);
    }

    public function test_what_the_provider_refuses_is_said(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);
        $this->provider();
        $this->leave();
        $this->assertRefused($this->get('/auth/sso/acme/callback?'.http_build_query(['error' => 'access_denied', 'state' => $this->idp->state()])), 'the provider said access_denied');

        // A code that was asked with another verifier
        $this->leave();
        $state = $this->idp->state();
        $this->idp->receive(FakeIdentityProvider::ISSUER.'/authorize?code_challenge=of-somebody-else');
        $this->assertRefused($this->get('/auth/sso/acme/callback?'.http_build_query(['code' => 'code-1', 'state' => $state])), 'token-rejected:invalid_grant');
    }

    public function test_the_address_comes_from_userinfo_when_the_token_has_none(): void
    {
        $ada = User::factory()->create(['email' => 'ada@example.com']);
        $this->provider();
        unset($this->idp->person['email'], $this->idp->person['email_verified']);

        $this->idp->userInfo = ['sub' => 'somebody-else', 'email' => 'ada@example.com', 'email_verified' => true];
        $this->assertRefused($this->signIn(), 'no verified address');

        $this->idp->userInfo['sub'] = 'subject-ada';
        $this->signIn();
        $this->assertAuthenticatedAs($ada);
    }

    public function test_new_keys_of_the_provider_are_asked_for(): void
    {
        $ada = User::factory()->create(['email' => 'ada@example.com']);
        $this->provider();
        $this->signIn();
        $this->post('/logout');
        $this->idp->keyId = 'key-2';
        $this->signIn();
        $this->assertAuthenticatedAs($ada);
        $this->assertSame(2, $this->idp->jwksRequests);
    }

    public function test_a_provider_with_another_name_or_without_https_is_refused(): void
    {
        $provider = $this->provider();
        $this->idp->discovery['issuer'] = 'https://somewhere-else.example.test';
        $this->assertRefused($this->get('/auth/sso/acme'), 'issuer-mismatch');

        $provider->update(['issuer' => 'http://idp.example.test']);
        $this->assertRefused($this->get('/auth/sso/acme'), 'insecure-url');
        Http::assertNotSent(fn ($request) => str_starts_with($request->url(), 'http://'));
    }

    public function test_the_second_factor_of_hub_is_asked_only_when_the_provider_leaves_it_here(): void
    {
        $ada = User::factory()->create(['email' => 'ada@example.com']);
        app(TwoFactor::class)->start($ada);
        $totp = new Google2FA;
        $code = fn (int $steps) => $totp->oathTotp($ada->fresh()->two_factor_secret, $totp->getTimestamp() + $steps);
        app(TwoFactor::class)->confirm($ada, $code(-1));
        $provider = $this->provider();

        $this->signIn()->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($ada);
        $this->post('/logout');

        $provider->update(['requires_second_factor' => true]);
        $this->signIn()->assertRedirect('/two-factor-challenge');
        $this->assertGuest();
        $this->post('/two-factor-challenge', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertSame('Acme ID, wrong second factor', AuditEvent::firstWhere('action', AuditAction::SignInFailed)->subject);
        $this->post('/two-factor-challenge', ['code' => $code(0)])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($ada);
        $this->assertSame('Acme ID and second factor', AuditEvent::where('action', AuditAction::SignedIn)->latest('id')->first()->subject);
    }

    public function test_a_hub_that_asks_everybody_for_a_second_factor_believes_the_provider(): void
    {
        config(['hub.require_two_factor' => true]);
        $ada = User::factory()->create(['email' => 'ada@example.com']);
        $provider = $this->provider();

        $this->signIn();
        $this->get('/projects')->assertOk();
        $this->post('/logout');

        // Not for a session that was opened with a password
        $this->post('/login', ['email' => $ada->email, 'password' => 'password']);
        $this->get('/projects')->assertRedirect('/settings/security');
        $this->post('/logout');

        $provider->update(['requires_second_factor' => true]);
        $this->signIn();
        $this->get('/projects')->assertRedirect('/settings/security');
    }

    public function test_with_single_sign_on_only_passwords_and_passkeys_are_for_administrators(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'email' => 'admin@example.com']);
        $ada = User::factory()->create(['email' => 'ada@example.com']);
        $this->provider();
        SsoSettings::setOnly(true);
        config(['hub.registration' => true]);

        $this->get('/login')->assertInertia(fn (Assert $page) => $page->where('passwords', false)->where('canRegister', false));
        $this->get('/login?local=1')->assertInertia(fn (Assert $page) => $page->where('passwords', true));
        $this->get('/register')->assertNotFound();
        $this->post('/login', ['email' => $ada->email, 'password' => 'wrong'])->assertSessionHasErrors(['email' => __('auth.failed')]);
        $this->post('/login', ['email' => $ada->email, 'password' => 'password'])->assertSessionHasErrors(['email' => 'On this Hub passwords are for administrators. Sign in with Acme ID.']);
        $this->assertGuest();

        foreach ([[$ada, false], [$admin, true]] as [$user, $allowed]) {
            $passkey = $user->passkeys()->create(['name' => 'Laptop', 'credential_id' => bin2hex(random_bytes(8)), 'credential' => []]);
            $this->assertSame($allowed, Passkeys::allowsLogin(request(), $passkey));
        }

        // A session from before the rule ends at the next page
        $this->actingAs($ada)->get('/projects')->assertRedirect('/login')->assertSessionHasErrors('sso');
        $this->assertGuest();

        $this->signIn()->assertRedirect('/dashboard');
        $this->get('/projects')->assertOk();
        $this->get('/settings/password')->assertInertia(fn (Assert $page) => $page->where('passwords', false));
        $this->post('/logout');

        $this->post('/login', ['email' => $admin->email, 'password' => 'password'])->assertRedirect('/dashboard');
        $this->get('/projects')->assertOk();
    }

    public function test_an_invitation_has_no_password_with_single_sign_on_only(): void
    {
        $link = app(Invitations::class)->bring('ada@example.com', null, [], User::factory()->create(['is_admin' => true]))['link'];
        $this->provider();
        SsoSettings::setOnly(true);

        $this->get($link)->assertInertia(fn (Assert $page) => $page->where('passwords', false));
        $this->post($link, ['name' => 'Ada', 'password' => 'a new password', 'password_confirmation' => 'a new password'])->assertSessionHasErrors('name');
        $this->assertGuest();
        $this->signIn('?invitation='.basename($link))->assertRedirect('/dashboard');
    }

    public function test_the_log_does_not_say_that_a_passkey_opened_what_it_did_not(): void
    {
        $ada = User::factory()->create();
        $passkey = $ada->passkeys()->create(['name' => 'Laptop', 'credential_id' => 'x', 'credential' => []]);
        $this->provider();
        SsoSettings::setOnly(true);
        app('router')->post('/test-passkey', fn () => event(new PasskeyVerified($ada, $passkey)))->middleware('web')->name('passkey.login');

        $this->post('/test-passkey');
        $this->assertSame(0, AuditEvent::where('action', AuditAction::SignedIn)->count());
        $this->assertSame(1, AuditEvent::where('action', AuditAction::SignInFailed)->count());
    }

    public function test_without_a_provider_passwords_are_back_for_everybody(): void
    {
        $ada = User::factory()->create();
        SsoSettings::setOnly(true);
        $this->get('/login')->assertInertia(fn (Assert $page) => $page->where('passwords', true));
        $this->post('/login', ['email' => $ada->email, 'password' => 'password'])->assertRedirect('/dashboard');
        $this->get('/projects')->assertOk();
    }

    public function test_signing_out_goes_through_the_provider_when_asked(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);
        $provider = $this->provider(['logout_at_provider' => true]);
        $this->signIn();

        $location = (string) $this->post('/logout', [], ['X-Inertia' => 'true'])->assertStatus(409)->headers->get('X-Inertia-Location');
        $this->assertGuest();
        $this->assertStringStartsWith(FakeIdentityProvider::ISSUER.'/logout?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame(['hub', route('login')], [$query['client_id'], $query['post_logout_redirect_uri']]);
        $this->assertCount(3, explode('.', $query['id_token_hint']));

        $provider->update(['logout_at_provider' => false]);
        $this->signIn();
        $this->post('/logout')->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_the_pages_that_ask_who_you_are_are_opened_by_the_provider(): void
    {
        $ada = User::factory()->create(['email' => 'ada@example.com']);
        $this->provider();
        $this->signIn();
        $this->get('/settings/tokens')->assertOk();

        $this->travel(4)->hours();
        $this->get('/settings/tokens')->assertRedirect('/confirm-password');
        $this->get('/confirm-password')->assertInertia(fn (Assert $page) => $page->component('auth/confirm-password')->where('provider', ['slug' => 'acme', 'name' => 'Acme ID'])->where('has_password', true));
        $this->signIn('?confirm=1')->assertRedirect('/settings/tokens');
        $this->assertAuthenticatedAs($ada);
        $this->get('/settings/tokens')->assertOk();
    }

    /** A provider that keeps people signed in for days must not answer for them in silence. */
    public function test_an_old_proof_of_the_provider_is_not_enough(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);
        $this->provider();
        $this->idp->person['auth_time'] = time() - 86400;

        $this->signIn()->assertRedirect('/dashboard');
        $this->get('/settings/tokens')->assertRedirect('/confirm-password');

        // Hub sends them back there, to be asked for the password
        $again = $this->signIn('?confirm=1');
        parse_str((string) parse_url((string) $again->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertSame('login', $query['prompt']);

        $this->idp->receive((string) $again->headers->get('Location'));
        $this->comeBack()->assertRedirect('/confirm-password')->assertSessionHasErrors('sso');
        $this->get('/settings/tokens')->assertRedirect('/confirm-password');

        $this->idp->receive((string) $this->signIn('?confirm=1')->headers->get('Location'));
        $this->idp->person['auth_time'] = time();
        $this->comeBack()->assertRedirect('/settings/tokens');
        $this->get('/settings/tokens')->assertOk();
    }

    public function test_coming_back_as_somebody_else_changes_nothing(): void
    {
        $grace = User::factory()->create(['email' => 'grace@example.com']);
        User::factory()->create(['email' => 'ada@example.com']);
        $this->provider(['create_users' => true]);

        $this->actingAs($grace)->signIn('?confirm=1')->assertRedirect('/confirm-password')->assertSessionHasErrors('sso');
        $this->assertAuthenticatedAs($grace);
        $this->assertNull(session('auth.password_confirmed_at'));
        $this->assertSame(0, SsoIdentity::count());

        // The launcher of the provider, for who is in already
        $this->get('/auth/sso/acme')->assertRedirect('/dashboard');
    }

    public function test_an_account_without_a_password_chooses_one_or_goes_away(): void
    {
        $this->provider(['create_users' => true]);
        $this->signIn();
        $ada = User::sole();

        $this->travel(4)->hours();
        $new = ['password' => 'a new password', 'password_confirmation' => 'a new password'];
        $this->from('/settings/password')->put('/settings/password', $new)->assertRedirect('/confirm-password');
        $this->from('/settings/profile')->delete('/settings/profile')->assertRedirect('/confirm-password');
        $this->assertNotNull($ada->fresh());

        $this->signIn('?confirm=1')->assertRedirect('/settings/profile');
        $this->put('/settings/password', $new)->assertSessionHasNoErrors();
        $this->assertTrue($ada->fresh()->has_password);
        // From now on it is asked, as for everybody
        $this->put('/settings/password', $new)->assertSessionHasErrors('current_password');
        $this->delete('/settings/profile')->assertSessionHasErrors('password');

        $ada->fresh()->forceFill(['has_password' => false])->save();
        $this->actingAs($ada->fresh())->delete('/settings/profile')->assertRedirect('/');
        $this->assertSame([0, 0], [User::count(), SsoIdentity::count()]);
    }

    public function test_a_provider_can_be_written_in_the_environment(): void
    {
        config(['sso.provider' => [
            'slug' => 'acme', 'name' => 'Acme ID', 'issuer' => FakeIdentityProvider::ISSUER, 'client_id' => 'hub', 'client_secret' => 'environment-secret',
            'create_users' => true, 'allowed_domains' => 'example.com, example.org', 'role_claim' => 'roles', 'role_map' => 'admin=admin, member=member, x=owner', 'sync_roles' => true,
        ]]);
        $this->idp->person['roles'] = ['admin'];

        $this->get('/login')->assertInertia(fn (Assert $page) => $page->where('providers.0.name', 'Acme ID'));
        $this->signIn();
        $this->assertTrue(auth()->user()->isAdmin());
        $this->assertSame(0, SsoProvider::count());
        $this->assertSame('environment-secret', $this->idp->tokenRequests[0]['client_secret']);
        $this->assertCount(2, SsoProvider::fromEnvironment()->role_map);

        $page = $this->get('/single-sign-on')->assertInertia(fn (Assert $page) => $page->where('providers.0.from_environment', true)->where('providers.0.people', 1)->where('providers.0.id', null));
        $this->assertStringNotContainsString('environment-secret', $page->getContent());
    }

    public function test_a_public_client_has_pkce_alone_and_some_providers_want_the_secret_in_the_header(): void
    {
        $ada = User::factory()->create(['email' => 'ada@example.com']);
        $provider = $this->provider(['client_secret' => null]);
        $this->signIn();
        $this->assertAuthenticatedAs($ada);
        $this->assertArrayNotHasKey('client_secret', $this->idp->tokenRequests[0]);
        $this->post('/logout');

        cache()->flush();
        $this->idp->discovery['token_endpoint_auth_methods_supported'] = ['client_secret_basic'];
        $provider->update(['client_secret' => 'provider-secret']);
        $this->signIn();
        $this->assertSame('Basic '.base64_encode('hub:provider-secret'), $this->idp->tokenRequests[1]['authorization']);
        $this->assertArrayNotHasKey('client_secret', $this->idp->tokenRequests[1]);
    }

    public function test_what_the_provider_says_is_in_the_data_of_the_person(): void
    {
        $ada = User::factory()->create(['email' => 'ada@example.com']);
        $this->provider();
        $this->signIn();
        $data = json_decode($this->get('/settings/profile/export')->streamedContent(), true);
        $this->assertSame(['acme', 'subject-ada', 'ada@example.com'], [$data['single_sign_on'][0]['provider'], $data['single_sign_on'][0]['id_there'], $data['single_sign_on'][0]['email']]);
        $this->assertSame($ada->email, $data['account']['email']);
    }
}
