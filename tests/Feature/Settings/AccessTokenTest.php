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

    public function test_a_new_token_is_shown_once_and_only_its_hash_is_stored(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/settings/tokens', ['name' => 'laptop', 'expires_in' => 30]);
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
            ->where('tokens.0.name', 'laptop')
            ->missing('tokens.0.token_hash'));
    }

    public function test_a_token_without_expiry_never_expires(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/settings/tokens', ['name' => 'ci'])->assertSessionHasNoErrors();

        $this->assertNull($user->accessTokens()->sole()->expires_at);
    }

    public function test_a_token_is_for_git_only_unless_the_api_is_asked_for(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/settings/tokens', ['name' => 'laptop'])->assertSessionHasNoErrors();
        $this->post('/settings/tokens', ['name' => 'cipi', 'api' => true])->assertSessionHasNoErrors();

        $this->assertSame(['laptop' => false, 'cipi' => true], $user->accessTokens()->orderBy('id')->pluck('api', 'name')->all());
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
