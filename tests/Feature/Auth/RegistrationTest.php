<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_screen_can_be_rendered()
    {
        $response = $this->get('/register');

        $response->assertStatus(200);
    }

    public function test_new_users_can_register()
    {
        $response = $this->post('/register', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_registration_can_be_closed(): void
    {
        config(['hub.registration' => false]);

        $this->get('/register')->assertNotFound();

        $this->post('/register', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertNotFound();

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_the_login_page_only_offers_registration_when_it_is_open(): void
    {
        $this->get('/login')->assertInertia(fn ($page) => $page->where('canRegister', true));

        config(['hub.registration' => false]);

        $this->get('/login')->assertInertia(fn ($page) => $page->where('canRegister', false));
    }

    public function test_the_setting_reads_yes_and_no_as_well_as_true_and_false(): void
    {
        foreach (['no' => false, 'off' => false, 'false' => false, '0' => false, 'yes' => true, 'true' => true] as $value => $expected) {
            putenv("HUB_REGISTRATION={$value}");
            $config = require config_path('hub.php');

            $this->assertSame($expected, $config['registration'], "HUB_REGISTRATION={$value}");
        }

        putenv('HUB_REGISTRATION');
    }
}
