<?php

namespace Tests\Feature\Auth;

use App\Enums\AuditAction;
use App\Models\AuditEvent;
use App\Models\User;
use App\Services\Security\TwoFactor;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class TwoFactorTest extends TestCase
{
    use RefreshDatabase;

    /** The code an app shows, in half minutes from now. */
    private function code(User $user, int $steps = 0): string
    {
        $totp = new Google2FA;

        return $totp->oathTotp($user->fresh()->two_factor_secret, $totp->getTimestamp() + $steps);
    }

    /**
     * @return array{0: User, 1: list<string>} somebody who turned it on a minute ago, and the recovery codes
     */
    private function withTwoFactor(): array
    {
        $user = User::factory()->create();
        app(TwoFactor::class)->start($user);
        $codes = app(TwoFactor::class)->confirm($user, $this->code($user, -1));

        return [$user, $codes];
    }

    private function password(User $user, bool $remember = false): void
    {
        $this->post('/login', ['email' => $user->email, 'password' => 'password', 'remember' => $remember])->assertRedirect('/two-factor-challenge');
        $this->assertGuest();
    }

    public function test_it_is_turned_on_with_a_code_of_the_app_and_gives_recovery_codes_once(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

        $this->from('/settings/security')->post('/settings/two-factor')->assertRedirect('/settings/security');
        $this->assertFalse($user->fresh()->hasTwoFactor());
        $this->get('/settings/security')->assertInertia(fn (Assert $page) => $page
            ->component('settings/security')
            ->where('two_factor.enabled', false)
            ->where('two_factor.setup.key', $user->fresh()->two_factor_secret)
            ->where('two_factor.setup.qr', fn (string $svg) => str_starts_with($svg, '<svg') && ! str_contains($svg, '<script')));

        $this->post('/settings/two-factor/confirm', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertFalse($user->fresh()->hasTwoFactor());

        $this->post('/settings/two-factor/confirm', ['code' => $this->code($user)])->assertSessionHasNoErrors();
        $codes = session('recovery_codes');
        $this->assertTrue($user->fresh()->hasTwoFactor());
        $this->assertCount(10, array_unique($codes));

        // The key is never shown again, and neither are the codes after this page
        $this->get('/settings/security')->assertInertia(fn (Assert $page) => $page->where('recovery_codes', $codes)->where('two_factor.setup', null)->where('two_factor.recovery_codes_left', 10));
        $this->get('/settings/security')->assertInertia(fn (Assert $page) => $page->where('recovery_codes', null));
        $this->assertDatabaseHas('audit_events', ['action' => 'two_factor.enabled', 'user_id' => $user->id, 'door' => 'browser']);
    }

    public function test_the_database_and_the_pages_never_show_the_key_or_the_codes(): void
    {
        [$user, $codes] = $this->withTwoFactor();
        $row = (array) DB::table('users')->first();

        $this->assertStringNotContainsString($user->fresh()->two_factor_secret, implode(' ', $row));
        $this->assertStringNotContainsString($codes[0], implode(' ', $row));
        $this->actingAs($user)->get('/projects')->assertInertia(fn (Assert $page) => $page
            ->where('auth.user.email', $user->email)->missing('auth.user.two_factor_secret')->missing('auth.user.two_factor_recovery_codes')->missing('auth.user.two_factor_confirmed_at'));
    }

    public function test_the_password_alone_does_not_sign_in(): void
    {
        [$user] = $this->withTwoFactor();

        $this->password($user);
        $this->get('/projects')->assertRedirect('/login');
        $this->get('/two-factor-challenge')->assertInertia(fn (Assert $page) => $page->component('auth/two-factor-challenge'));

        $this->post('/two-factor-challenge', ['code' => $this->code($user)])->assertRedirect('/projects');
        $this->assertAuthenticatedAs($user);
        // The password was typed a moment ago
        $this->get('/settings/security')->assertOk();
    }

    public function test_remember_me_survives_the_second_step(): void
    {
        [$user] = $this->withTwoFactor();
        $name = auth()->guard('web')->getRecallerName();

        $this->password($user, remember: true);
        $this->post('/two-factor-challenge', ['code' => $this->code($user)])->assertCookie($name);
    }

    public function test_a_code_works_once(): void
    {
        [$user] = $this->withTwoFactor();
        $code = $this->code($user);

        $this->password($user);
        $this->post('/two-factor-challenge', ['code' => $code]);
        $this->assertAuthenticatedAs($user);
        $this->post('/logout');

        $this->password($user);
        $this->post('/two-factor-challenge', ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_an_old_code_does_not_work(): void
    {
        [$user] = $this->withTwoFactor();

        $this->assertFalse(app(TwoFactor::class)->accepts($user, $this->code($user, -4)));
        $this->assertFalse(app(TwoFactor::class)->accepts($user, $this->code($user, 4)));
        $this->assertTrue(app(TwoFactor::class)->accepts($user, $this->code($user, 1)));
    }

    public function test_a_recovery_code_opens_the_account_once_however_it_is_typed(): void
    {
        [$user, $codes] = $this->withTwoFactor();

        $this->password($user);
        $this->post('/two-factor-challenge', ['code' => ' '.strtoupper(str_replace('-', ' ', $codes[3]))])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
        $this->assertCount(9, $user->fresh()->two_factor_recovery_codes);
        $this->assertDatabaseHas('audit_events', ['action' => 'two_factor.recovery_code_used', 'subject' => '9 left']);
        $this->post('/logout');

        $this->password($user);
        $this->post('/two-factor-challenge', ['code' => $codes[3]])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_a_backup_on_a_server_with_another_key_locks_nobody_out(): void
    {
        [$user, $codes] = $this->withTwoFactor();
        DB::table('users')->update(['two_factor_secret' => (new Encrypter(random_bytes(32), 'aes-256-cbc'))->encryptString('OTHER')]);

        $this->password($user);
        $this->post('/two-factor-challenge', ['code' => '123456'])->assertSessionHasErrors('code');
        $this->post('/two-factor-challenge', ['code' => $codes[0]])->assertRedirect('/dashboard');
        $this->get('/settings/security')->assertOk();
        $this->artisan('hub:reset-two-factor', ['email' => $user->email])->assertSuccessful();
        $this->assertFalse($user->fresh()->hasTwoFactor());
    }

    public function test_guessing_stops_after_five_wrong_codes_and_is_written_down(): void
    {
        [$user] = $this->withTwoFactor();
        $this->password($user);

        for ($i = 0; $i < 5; $i++) {
            $this->post('/two-factor-challenge', ['code' => '000000'])->assertSessionHasErrors('code');
        }

        // Even the right one now, and even after typing the password again
        $this->password($user);
        $this->post('/two-factor-challenge', ['code' => $this->code($user)])->assertSessionHasErrors('code');
        $this->assertGuest();
        $this->assertSame(5, AuditEvent::where('action', AuditAction::SignInFailed)->where('user_id', $user->id)->count());
    }

    public function test_the_challenge_needs_a_password_first_and_does_not_wait_forever(): void
    {
        [$user] = $this->withTwoFactor();

        $this->get('/two-factor-challenge')->assertRedirect('/login');
        $this->post('/two-factor-challenge', ['code' => $this->code($user)])->assertRedirect('/login');

        $this->password($user);
        $this->travel(11)->minutes();
        $this->post('/two-factor-challenge', ['code' => $this->code($user)])->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_new_recovery_codes_replace_the_old_ones(): void
    {
        [$user, $old] = $this->withTwoFactor();
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])->post('/settings/two-factor/recovery-codes');
        $new = session('recovery_codes');

        $this->assertCount(10, $new);
        $this->assertFalse(app(TwoFactor::class)->accepts($user->fresh(), $old[0]));
        $this->assertTrue(app(TwoFactor::class)->accepts($user->fresh(), $new[0]));
    }

    public function test_turning_it_off_or_starting_again_needs_the_password(): void
    {
        [$user] = $this->withTwoFactor();
        $this->actingAs($user);

        $this->delete('/settings/two-factor')->assertRedirect('/confirm-password');
        $this->post('/settings/two-factor/recovery-codes')->assertRedirect('/confirm-password');
        $this->get('/settings/security')->assertRedirect('/confirm-password');
        $this->assertTrue($user->fresh()->hasTwoFactor());

        $this->withSession(['auth.password_confirmed_at' => time()]);
        // A new key would replace the one that works
        $this->post('/settings/two-factor')->assertStatus(409);
        $this->assertTrue($user->fresh()->hasTwoFactor());

        $this->delete('/settings/two-factor');
        $this->assertFalse($user->fresh()->hasTwoFactor());
        $this->assertNull($user->fresh()->two_factor_secret);
        $this->assertDatabaseHas('audit_events', ['action' => 'two_factor.disabled', 'user_id' => $user->id]);
    }

    public function test_a_hub_can_ask_everybody_for_a_second_factor(): void
    {
        config(['hub.require_two_factor' => true]);
        $user = User::factory()->create();

        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/projects')->assertRedirect('/settings/security');
        $this->post('/projects', ['name' => 'Shop'])->assertRedirect('/settings/security');
        $this->get('/settings/tokens')->assertRedirect('/settings/security');
        $this->get('/settings/security')->assertInertia(fn (Assert $page) => $page->where('required', true));

        $this->post('/settings/two-factor');
        $this->post('/settings/two-factor/confirm', ['code' => $this->code($user)]);
        $this->actingAs($user->fresh())->get('/projects')->assertOk();
    }

    public function test_the_server_lets_in_somebody_who_lost_everything(): void
    {
        [$user] = $this->withTwoFactor();
        $user->passkeys()->create(['name' => 'Phone', 'credential_id' => 'abc', 'credential' => []]);

        $this->artisan('hub:reset-two-factor', ['email' => 'nobody@example.test'])->assertFailed();
        $this->artisan('hub:reset-two-factor', ['email' => $user->email])->assertSuccessful();

        $this->assertFalse($user->fresh()->hasStrongSignIn());
        $this->assertDatabaseHas('audit_events', ['action' => 'two_factor.disabled', 'door' => 'server']);
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
    }
}
