<?php

namespace Tests\Feature\Auth;

use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Passkeys\Passkey;
use Tests\TestCase;

/**
 * The ceremonies are laravel/passkeys' and tested there: this is what Hub
 * decides about them.
 */
class PasskeyTest extends TestCase
{
    use RefreshDatabase;

    private function passkey(User $user, string $name = 'MacBook'): Passkey
    {
        return $user->passkeys()->create(['name' => $name, 'credential_id' => bin2hex(random_bytes(8)), 'credential' => []]);
    }

    public function test_signing_in_with_one_asks_for_this_hub_and_for_a_fingerprint_or_a_pin(): void
    {
        $options = $this->getJson('/passkeys/login/options')->assertOk()->json('options');

        $this->assertSame(parse_url(config('app.url'), PHP_URL_HOST), $options['rpId']);
        $this->assertSame('required', $options['userVerification']);
        // Says nothing of who has an account here
        $this->assertSame([], $options['allowCredentials'] ?? []);
    }

    public function test_adding_and_deleting_one_needs_the_password(): void
    {
        $user = User::factory()->create();
        $passkey = $this->passkey($user);
        $this->actingAs($user);

        $this->getJson('/user/passkeys/options')->assertStatus(423);
        $this->deleteJson('/user/passkeys/'.$passkey->id)->assertStatus(423);

        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->getJson('/user/passkeys/options')->assertOk()->assertJsonPath('options.user.name', $user->email);
        $this->delete('/user/passkeys/'.$passkey->id)->assertRedirect();

        $this->assertSame(0, $user->passkeys()->count());
        // One line: Laravel finds the listener by itself, and nothing registers it twice
        $this->assertSame(['MacBook'], AuditEvent::where('action', 'passkey.removed')->pluck('subject')->all());
    }

    public function test_nobody_deletes_the_passkey_of_somebody_else(): void
    {
        $passkey = $this->passkey(User::factory()->create());

        $this->actingAs(User::factory()->create())->withSession(['auth.password_confirmed_at' => time()])->delete('/user/passkeys/'.$passkey->id)->assertForbidden();

        $this->assertModelExists($passkey);
    }

    public function test_the_page_lists_them_without_their_credential(): void
    {
        $user = User::factory()->create();
        $this->passkey($user);
        $this->passkey(User::factory()->create(), 'Not mine');

        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])->get('/settings/security')->assertInertia(fn (Assert $page) => $page
            ->has('passkeys', 1)->where('passkeys.0.name', 'MacBook')->missing('passkeys.0.credential')->missing('passkeys.0.credential_id'));
    }

    public function test_the_page_that_asks_for_the_password_offers_a_passkey_to_who_has_one(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/confirm-password')->assertInertia(fn (Assert $page) => $page->where('has_passkeys', false));
        $this->passkey($user);
        $this->get('/confirm-password')->assertInertia(fn (Assert $page) => $page->where('has_passkeys', true));
    }

    public function test_a_passkey_is_enough_where_a_second_factor_is_asked_of_everybody(): void
    {
        config(['hub.require_two_factor' => true]);
        $user = User::factory()->create();

        $this->actingAs($user)->get('/projects')->assertRedirect('/settings/security');
        $this->passkey($user);
        $this->get('/projects')->assertOk();
    }
}
