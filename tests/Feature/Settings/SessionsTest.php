<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SessionsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config(['session.driver' => 'database']);
        $this->user = User::factory()->create();
        $this->elsewhere($this->user, 'phone');
        $this->elsewhere(User::factory()->create(), 'not-mine');
    }

    private function elsewhere(User $user, string $id): void
    {
        DB::table('sessions')->insert(['id' => $id, 'user_id' => $user->id, 'ip_address' => '203.0.113.7', 'user_agent' => 'iPhone Safari/605', 'payload' => '', 'last_activity' => time() - 60]);
    }

    public function test_a_person_sees_the_browsers_they_are_signed_in_with(): void
    {
        $this->actingAs($this->user)->withSession(['auth.password_confirmed_at' => time()])->get('/settings/security')->assertInertia(fn (Assert $page) => $page
            ->has('sessions', 1)
            ->where('sessions.0.ip', '203.0.113.7')
            // Whoever knows the id of a session has the session
            ->where('sessions.0.id', hash('sha256', 'phone')));
    }

    public function test_the_others_are_signed_out_and_not_remembered(): void
    {
        $token = $this->user->remember_token;

        $this->actingAs($this->user)->withSession(['auth.password_confirmed_at' => time()])->delete('/settings/sessions');

        $this->assertDatabaseMissing('sessions', ['id' => 'phone']);
        $this->assertDatabaseHas('sessions', ['id' => 'not-mine']);
        $this->assertNotSame($token, $this->user->fresh()->remember_token);
        $this->assertDatabaseHas('audit_events', ['action' => 'account.sessions_ended', 'user_id' => $this->user->id]);
    }

    public function test_a_new_password_signs_out_the_others(): void
    {
        $this->actingAs($this->user)->put('/settings/password', ['current_password' => 'password', 'password' => 'a-new-password', 'password_confirmation' => 'a-new-password'])->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('sessions', ['id' => 'phone']);
        $this->assertDatabaseHas('audit_events', ['action' => 'account.password_changed']);
    }

    public function test_a_password_reset_by_e_mail_signs_out_everybody(): void
    {
        $this->post('/reset-password', ['token' => Password::createToken($this->user), 'email' => $this->user->email, 'password' => 'a-new-password', 'password_confirmation' => 'a-new-password'])->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('sessions', ['id' => 'phone']);
        $this->assertDatabaseHas('audit_events', ['action' => 'account.password_reset', 'user_id' => $this->user->id]);
    }
}
