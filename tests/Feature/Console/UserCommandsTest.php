<?php

namespace Tests\Feature\Console;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UserCommandsTest extends TestCase
{
    use RefreshDatabase;

    public function test_make_user_creates_an_account_that_can_sign_in(): void
    {
        $this->artisan('hub:make-user', ['--name' => 'Ada Lovelace', '--email' => 'ada@example.com'])
            ->expectsQuestion('Password (leave empty to generate one)', 'a-long-enough-password')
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
            ->assertSuccessful();

        $this->assertTrue(Hash::check('another-long-password', $user->fresh()->password));
    }

    public function test_reset_password_for_an_unknown_account_fails(): void
    {
        $this->artisan('hub:reset-password', ['email' => 'nobody@example.com'])
            ->expectsOutputToContain('no account')
            ->assertFailed();
    }
}
