<?php

namespace Tests\Feature;

use App\Enums\AuditAction;
use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class UpdatesTest extends TestCase
{
    use RefreshDatabase;

    private string $state;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->state = tempnam(sys_get_temp_dir(), 'hub-update-state');
        // Any file that is there will do: sudo and hub-admin are never run by these tests
        config(['hub.server.admin' => __FILE__, 'hub.server.update_state' => $this->state]);
        Process::fake();
        Process::preventStrayProcesses();

        $this->admin = User::factory()->create();
        $this->admin->forceFill(['is_admin' => true])->save();
        $this->known();
        $this->withSession(['auth.password_confirmed_at' => time()]);
    }

    protected function tearDown(): void
    {
        @unlink($this->state);

        parent::tearDown();
    }

    /** @param array<string, mixed> $state */
    private function known(array $state = []): void
    {
        file_put_contents($this->state, json_encode($state + [
            'channel' => 'stable', 'version' => '1.0.0', 'repository' => 'https://github.com/andreapollastri/hub', 'nightly' => '04:23', 'auto' => true,
            'current' => '1.0.0', 'latest' => '1.1.0', 'main' => 'main-0a1b2c3', 'target' => '1.1.0', 'update_available' => true, 'waiting_reason' => '',
            'checked_at' => '2026-12-28T04:23:00Z', 'status' => 'ok', 'message' => 'Updated from 0.9.0 to 1.0.0.', 'pid' => null,
            'started_at' => '2026-12-27T04:23:00Z', 'finished_at' => '2026-12-27T04:25:00Z', 'automatic' => true, 'log' => ['[04:23:00] Backup'],
        ]));
    }

    /** @param list<string> $arguments */
    private function assertAsked(array $arguments): void
    {
        Process::assertRan(fn ($process) => $process->command === ['sudo', '-n', __FILE__, 'update', ...$arguments]);
    }

    public function test_only_administrators_reach_the_updates(): void
    {
        $this->get('/updates')->assertRedirect('/login');
        $this->actingAs(User::factory()->create());

        $this->get('/updates')->assertForbidden();
        $this->get('/updates/status')->assertForbidden();
        $this->post('/updates')->assertForbidden();
        $this->post('/updates/check')->assertForbidden();
        $this->put('/updates/channel', ['channel' => 'beta'])->assertForbidden();
        $this->put('/updates/automatic', ['automatic' => false])->assertForbidden();
        Process::assertNothingRan();
    }

    public function test_the_password_is_asked_again(): void
    {
        $this->withSession(['auth.password_confirmed_at' => time() - 100000]);

        $this->actingAs($this->admin)->get('/updates')->assertRedirect('/confirm-password');
        $this->actingAs($this->admin)->post('/updates')->assertRedirect('/confirm-password');
        Process::assertNothingRan();
    }

    public function test_the_page_shows_what_the_updater_knows(): void
    {
        $this->actingAs($this->admin)->get('/updates')->assertInertia(fn (Assert $page) => $page
            ->component('server/updates')
            ->where('updates.managed', true)
            ->where('updates.installed', ['name' => '1.0.0', 'url' => 'https://github.com/andreapollastri/hub/releases/tag/1.0.0'])
            ->where('updates.newest.name', '1.1.0')
            ->where('updates.available', '1.1.0')
            ->where('updates.waiting', null)
            ->where('updates.changelog', 'https://github.com/andreapollastri/hub/blob/HEAD/CHANGELOG.md')
            ->where('updates.checked_at', strtotime('2026-12-28T04:23:00Z'))
            ->where('updates.running', false)
            ->where('updates.last.status', 'ok')
            ->where('updates.last.automatic', true)
            ->where('updates.last.log', ['[04:23:00] Backup']));
    }

    public function test_it_says_why_a_build_waits(): void
    {
        $this->known(['channel' => 'beta', 'current' => 'main-0a1b2c3', 'update_available' => false, 'waiting_reason' => 'behind']);

        $this->actingAs($this->admin)->get('/updates')->assertInertia(fn (Assert $page) => $page
            ->where('updates.newest', ['name' => 'main-0a1b2c3', 'url' => 'https://github.com/andreapollastri/hub/commit/0a1b2c3'])
            ->where('updates.available', null)
            ->where('updates.waiting', 'Hub runs main-0a1b2c3, newer than 1.1.0: it stays there until a newer build of this channel contains it.'));
    }

    public function test_an_administrator_checks_and_updates(): void
    {
        $this->actingAs($this->admin);

        $this->post('/updates/check')->assertRedirect('/updates')->assertSessionHasNoErrors();
        $this->assertAsked(['check']);

        $this->post('/updates')->assertRedirect('/updates')->assertSessionHasNoErrors();
        $this->assertAsked(['start']);

        $this->post('/updates', ['force' => true])->assertRedirect('/updates')->assertSessionHasNoErrors();
        $this->assertAsked(['start', '--force']);

        $this->assertSame(['1.1.0', 'Forced'], AuditEvent::where('action', AuditAction::UpdateStarted)->orderBy('id')->pluck('subject')->all());
    }

    public function test_an_administrator_changes_the_channel_and_the_night(): void
    {
        $this->actingAs($this->admin);

        $this->put('/updates/channel', ['channel' => 'beta'])->assertRedirect('/updates');
        $this->assertAsked(['channel', 'beta']);

        $this->put('/updates/automatic', ['automatic' => false])->assertRedirect('/updates');
        $this->assertAsked(['auto', 'off']);
        $this->assertSame(['Channel: beta', 'Every night: off'], AuditEvent::where('action', AuditAction::UpdatesChanged)->orderBy('id')->pluck('subject')->all());

        $this->put('/updates/channel', ['channel' => 'stable; reboot'])->assertSessionHasErrors('channel');
        $this->put('/updates/automatic', ['automatic' => 'maybe'])->assertSessionHasErrors('automatic');
        Process::assertRanTimes(fn () => true, 2);
    }

    public function test_what_the_server_refuses_is_said_on_the_page(): void
    {
        Process::fake(['*' => Process::result(errorOutput: "\e[1;31mERROR: an update is running\e[0m\n", exitCode: 1)]);

        $this->actingAs($this->admin)->post('/updates')->assertSessionHasErrors(['updates' => 'An update is running']);
        $this->assertSame(0, AuditEvent::where('action', AuditAction::UpdateStarted)->count());

        Process::fake(['*' => Process::result(errorOutput: 'sudo: a password is required', exitCode: 1)]);
        $this->actingAs($this->admin)->post('/updates')->assertSessionHasErrors(['updates' => 'The server does not let the web pages do this yet: run  hub-admin update --force  on it once.']);
    }

    public function test_an_update_that_runs_is_followed(): void
    {
        $this->known(['status' => 'running', 'message' => 'Updating Hub to 1.1.0', 'pid' => getmypid(), 'finished_at' => null]);
        $this->actingAs($this->admin)->getJson('/updates/status')->assertExactJson(['running' => true, 'message' => 'Updating Hub to 1.1.0']);
        $this->get('/updates')->assertInertia(fn (Assert $page) => $page->where('updates.running', true)->where('updates.last', null));
    }

    public function test_an_update_the_server_did_not_survive_is_not_running(): void
    {
        $this->known(['status' => 'running', 'message' => 'Updating Hub to 1.1.0', 'pid' => 2 ** 30, 'finished_at' => null]);
        $this->actingAs($this->admin)->getJson('/updates/status')->assertJson(['running' => false]);
        $this->get('/updates')->assertInertia(fn (Assert $page) => $page->where('updates.running', false)->where('updates.last.status', 'failed'));

        // Asked for from the page, and never born
        $this->known(['status' => 'running', 'pid' => null, 'started_at' => gmdate('c', time() - 600)]);
        $this->getJson('/updates/status')->assertJson(['running' => false]);
        $this->known(['status' => 'running', 'pid' => null, 'started_at' => gmdate('c')]);
        $this->getJson('/updates/status')->assertJson(['running' => true]);
    }

    public function test_a_hub_installed_by_hand_says_so(): void
    {
        config(['hub.server.admin' => '/nowhere/hub-admin']);

        $this->actingAs($this->admin)->get('/updates')->assertInertia(fn (Assert $page) => $page->where('updates.managed', false));
        $this->post('/updates')->assertNotFound();
        Process::assertNothingRan();
    }
}
