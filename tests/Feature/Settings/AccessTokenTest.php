<?php

namespace Tests\Feature\Settings;

use App\Models\AccessToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AccessTokenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withSession(['auth.password_confirmed_at' => time()]);
    }

    public function test_the_password_is_asked_before_the_form_and_not_after_it(): void
    {
        $this->withSession(['auth.password_confirmed_at' => 0])->actingAs(User::factory()->create());

        $this->get('/settings/tokens')->assertRedirect('/confirm-password');
        $this->from('/projects')->post('/settings/tokens', ['name' => 'laptop', 'access' => 'git'])->assertRedirect('/confirm-password');
        $this->assertSame(0, AccessToken::count());

        // Back where it was asked from, such as the Clone dialog of a repository
        $this->post('/confirm-password', ['password' => 'password'])->assertRedirect('/projects');
    }

    public function test_a_new_token_is_shown_once_and_only_its_hash_is_stored(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/settings/tokens', ['name' => 'laptop', 'expires_in' => 30, 'access' => 'git']);
        $response->assertRedirect('/settings/tokens')->assertSessionHas('new_token');

        $plain = session('new_token');
        $token = $user->accessTokens()->sole();

        $this->assertStringStartsWith(AccessToken::PREFIX, $plain);
        $this->assertSame(hash('sha256', $plain), $token->token_hash);
        $this->assertTrue($token->expires_at->isBetween(now()->addDays(29), now()->addDays(31)));
        $this->assertSame($token->id, AccessToken::findUsable($plain)->id);

        $this->get('/settings/tokens')->assertInertia(fn (Assert $page) => $page
            ->component('settings/tokens')
            ->has('tokens', 1)
            ->where('new_token', $plain)
            ->where('tokens.0.name', 'laptop')
            ->where('tokens.0.access', 'Git')
            ->missing('tokens.0.token_hash'));
    }

    public function test_a_token_made_from_another_page_is_shown_there(): void
    {
        $this->actingAs(User::factory()->create())->from('/projects')
            ->post('/settings/tokens', ['name' => 'Git on this computer', 'access' => 'git'])
            ->assertRedirect('/projects');
        $plain = session('new_token');

        $this->get('/projects')->assertInertia(fn (Assert $page) => $page->where('new_token', $plain));
        $this->get('/projects')->assertInertia(fn (Assert $page) => $page->where('new_token', null));
    }

    public function test_a_token_says_what_it_opens(): void
    {
        $this->actingAs(User::factory()->create())->post('/settings/tokens', ['name' => 'ci'])->assertSessionHasErrors('access');
        $this->post('/settings/tokens', ['name' => 'ci', 'access' => 'everything'])->assertSessionHasErrors('access');

        $this->assertSame(0, AccessToken::count());
    }

    public function test_a_token_without_expiry_never_expires(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/settings/tokens', ['name' => 'ci', 'access' => 'read'])->assertSessionHasNoErrors();

        $this->assertNull($user->accessTokens()->sole()->expires_at);
    }

    public function test_a_revoked_token_stops_working(): void
    {
        $user = User::factory()->create();
        [$token, $plain] = AccessToken::issue($user, 'laptop');

        $this->actingAs($user)->delete('/settings/tokens/'.$token->id)->assertRedirect('/settings/tokens');

        $this->assertNull(AccessToken::findUsable($plain));
    }

    public function test_nobody_can_revoke_someone_elses_token(): void
    {
        [$token] = AccessToken::issue(User::factory()->create(), 'laptop');

        $this->actingAs(User::factory()->create())->delete('/settings/tokens/'.$token->id)->assertNotFound();

        $this->assertSame(1, AccessToken::count());
    }
}
