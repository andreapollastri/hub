<?php

namespace Tests\Feature\Console;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UserCommandsTest extends TestCase
{
    use RefreshDatabase;

    public function test_make_user_creates_an_account_that_can_sign_in(): void
    {
        $this->artisan('hub:make-user', ['--name' => 'Ada Lovelace', '--email' => 'ada@example.com'])
            ->expectsQuestion('Password (leave empty to generate one)', 'a-long-enough-password')
            ->expectsQuestion('Again', 'a-long-enough-password')
            ->expectsOutputToContain('Account created for ada@example.com.')
            ->assertSuccessful();

        $user = User::where('email', 'ada@example.com')->firstOrFail();

        $this->assertSame('Ada Lovelace', $user->name);
        $this->assertTrue(Hash::check('a-long-enough-password', $user->password));

        $this->post('/login', ['email' => 'ada@example.com', 'password' => 'a-long-enough-password']);
        $this->assertAuthenticatedAs($user);
    }

    public function test_make_user_generates_and_shows_a_password_when_none_is_given(): void
    {
        $this->artisan('hub:make-user', ['--name' => 'Ada', '--email' => 'ada@example.com'])
            ->expectsQuestion('Password (leave empty to generate one)', '')
            ->expectsOutputToContain('Password: ')
            ->assertSuccessful();

        $this->assertDatabaseHas('users', ['email' => 'ada@example.com']);
    }

    public function test_make_user_refuses_a_taken_address_a_bad_address_and_a_short_password(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);

        $this->artisan('hub:make-user', ['--name' => 'Ada', '--email' => 'ada@example.com'])->assertFailed();
        $this->artisan('hub:make-user', ['--name' => 'Ada', '--email' => 'not-an-address'])->assertFailed();

        $this->artisan('hub:make-user', ['--name' => 'Bob', '--email' => 'bob@example.com'])
            ->expectsQuestion('Password (leave empty to generate one)', 'short')
            ->expectsQuestion('Again', 'short')
            ->assertFailed();

        $this->assertDatabaseMissing('users', ['email' => 'bob@example.com']);
        $this->assertSame(1, User::count());
    }

    public function test_make_user_without_a_terminal_needs_everything_in_the_options(): void
    {
        $this->artisan('hub:make-user', ['--no-interaction' => true])->assertFailed();
        $this->artisan('hub:make-user', ['--name' => 'Ada', '--email' => 'ada@example.com', '--no-interaction' => true])
            ->expectsOutputToContain('--password-stdin')
            ->assertFailed();
    }

    public function test_reset_password_changes_the_password_of_an_account(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com']);

        $this->artisan('hub:reset-password', ['email' => 'ADA@example.com'])
            ->expectsQuestion('Password (leave empty to generate one)', 'another-long-password')
            ->expectsQuestion('Again', 'another-long-password')
            ->assertSuccessful();

        $this->assertTrue(Hash::check('another-long-password', $user->fresh()->password));
    }

    public function test_a_password_typed_twice_differently_changes_nothing(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com']);
        $before = $user->password;

        $this->artisan('hub:reset-password', ['email' => 'ada@example.com'])
            ->expectsQuestion('Password (leave empty to generate one)', 'another-long-password')
            ->expectsQuestion('Again', 'another-long-passw0rd')
            ->expectsOutputToContain('The two passwords differ.')
            ->assertFailed();

        $this->assertSame($before, $user->fresh()->password);

        $this->artisan('hub:make-user', ['--name' => 'Bob', '--email' => 'bob@example.com'])
            ->expectsQuestion('Password (leave empty to generate one)', 'another-long-password')
            ->expectsQuestion('Again', 'something-else-entirely')
            ->assertFailed();

        $this->assertDatabaseMissing('users', ['email' => 'bob@example.com']);
    }

    public function test_reset_password_signs_the_account_out_everywhere_and_leaves_the_others_alone(): void
    {
        config(['session.driver' => 'database']);

        $user = User::factory()->create(['email' => 'ada@example.com', 'remember_token' => 'the-old-remember-token']);
        $other = User::factory()->create();

        foreach ([[$user, 'session-of-ada-1'], [$user, 'session-of-ada-2'], [$other, 'session-of-another']] as [$owner, $id]) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $owner->id, 'payload' => '', 'last_activity' => time()]);
        }

        $this->artisan('hub:reset-password', ['email' => 'ada@example.com'])
            ->expectsQuestion('Password (leave empty to generate one)', 'another-long-password')
            ->expectsQuestion('Again', 'another-long-password')
            ->assertSuccessful();

        $this->assertSame(['session-of-another'], DB::table('sessions')->pluck('id')->all());
        $this->assertNotSame('the-old-remember-token', $user->fresh()->remember_token);
    }

    public function test_reset_password_for_an_unknown_account_fails(): void
    {
        $this->artisan('hub:reset-password', ['email' => 'nobody@example.com'])
            ->expectsOutputToContain('no account')
            ->assertFailed();
    }

    public function test_registration_is_opened_and_closed_from_the_server(): void
    {
        config(['hub.registration' => false]);
        $this->artisan('hub:registration')->expectsOutput('closed')->assertSuccessful();
        $this->artisan('hub:registration', ['state' => 'open'])->expectsOutput('open')->assertSuccessful();
        $this->get('/register')->assertOk();
        $this->artisan('hub:registration', ['state' => 'ajar'])->assertFailed();
    }
}
