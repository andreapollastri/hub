<?php

namespace Tests\Feature;

use App\Enums\ProjectRole;
use App\Models\Project;
use App\Models\Repository;
use App\Models\User;
use App\Models\Webhook;
use App\Services\Git\GitRepository;
use App\Services\Webhooks\WebhookDispatcher;
use App\Services\Webhooks\WebhookException;
use App\Services\Webhooks\WebhookTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'a-long-enough-secret';

    private Repository $repository;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        config(['hub.webhooks.allow_local' => true]);
        Sleep::fake();

        $project = Project::factory()->create(['slug' => 'shop']);
        $this->owner = User::factory()->create(['name' => 'Sara']);
        $project->addMember($this->owner, ProjectRole::Owner);
        $this->repository = $project->repositories()->create(['name' => 'api', 'slug' => 'api', 'default_branch' => 'main']);

        GitRepository::init($this->repository->storagePath())
            ->commitFile('main', null, 'README.md', "# api\n", 'Initial commit', 'Ada', 'ada@example.test');
    }

    private function webhook(string $url = 'https://ci.example.test/hook', ?string $branch = null): Webhook
    {
        return Webhook::register($this->repository, $this->owner, ['url' => $url, 'secret' => self::SECRET, 'branch' => $branch]);
    }

    /**
     * What Hub does after a push that left these refs, with the requests that wait for the end of the answer.
     *
     * @param  array<string, string>  $before
     * @param  array<string, string>|null  $after
     */
    private function pushed(array $before, ?array $after = null): void
    {
        app(WebhookDispatcher::class)->pushed($this->repository, $this->owner, $before, $after ?? $this->repository->git()->refs());
        $this->app->terminate();
    }

    public function test_a_push_calls_the_webhook_with_a_signed_request(): void
    {
        Http::fake(['*' => Http::response()]);
        $webhook = $this->webhook();
        $commit = $this->repository->git()->resolveCommit('main');

        $this->pushed([]);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($commit) {
            $this->assertSame('POST', $request->method());
            $this->assertSame(['push'], $request->header('X-Hub-Event'));
            $this->assertSame(['sha256='.hash_hmac('sha256', $request->body(), self::SECRET)], $request->header('X-Hub-Signature-256'));
            $this->assertTrue(str($request->header('X-Hub-Delivery')[0])->isUuid());
            $this->assertSame([
                'event' => 'push',
                'ref' => 'refs/heads/main',
                'before' => WebhookDispatcher::ZERO,
                'after' => $commit,
                'created' => true,
                'deleted' => false,
                'repository' => ['full_name' => 'shop/api', 'default_branch' => 'main', 'clone_url' => url('/git/shop/api.git'), 'html_url' => url('/projects/shop/api')],
                'pusher' => ['name' => 'Sara'],
            ], collect($request->data())->except('head_commit')->all());
            $this->assertSame(['Initial commit', 'Ada'], [$request['head_commit']['subject'], $request['head_commit']['author']]);
            $this->assertStringNotContainsString('@', $request->body(), 'No email address leaves Hub.');

            return true;
        });
        $this->assertSame(200, $webhook->fresh()->last_status);
        $this->assertNull($webhook->fresh()->last_error);
    }

    public function test_only_what_moved_and_what_was_asked_for_is_sent(): void
    {
        Http::fake(['*' => Http::response()]);
        $this->webhook('https://main.example.test', 'main');
        $this->webhook('https://all.example.test');
        $old = str_repeat('a', 40);
        $new = $this->repository->git()->resolveCommit('main');

        $this->pushed(
            ['refs/heads/main' => $new, 'refs/heads/gone' => $old, 'refs/heads/dev' => $old],
            ['refs/heads/main' => $new, 'refs/heads/dev' => $new, 'refs/tags/v1' => $new],
        );

        // main did not move, so nobody hears of it.
        $sent = Http::recorded()->map(fn (array $pair) => [$pair[0]->url(), $pair[0]['ref'], $pair[0]['deleted']])->all();
        $this->assertEqualsCanonicalizing([
            ['https://all.example.test', 'refs/heads/dev', false],
            ['https://all.example.test', 'refs/tags/v1', false],
            ['https://all.example.test', 'refs/heads/gone', true],
        ], $sent);
    }

    public function test_a_webhook_that_does_not_answer_is_tried_twice_and_then_left_alone(): void
    {
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;

            throw new ConnectionException('Connection refused');
        });
        $webhook = $this->webhook();
        $commit = $this->repository->git()->resolveCommit('main');

        $this->pushed([], ['refs/heads/main' => $commit, 'refs/heads/dev' => $commit]);

        $this->assertSame(2, $calls);
        $this->assertNull($webhook->fresh()->last_status);
        $this->assertSame('It did not answer.', $webhook->fresh()->last_error);
    }

    public function test_a_server_error_is_tried_again(): void
    {
        Http::fake(['*' => Http::sequence()->push('', 503)->push('', 204)]);
        $webhook = $this->webhook();

        $this->pushed([]);

        $this->assertSame(204, $webhook->fresh()->last_status);
    }

    public function test_a_commit_from_the_web_editor_calls_the_webhook(): void
    {
        Http::fake(['*' => Http::response()]);
        $this->webhook();
        $base = $this->repository->git()->resolveCommit('main');

        $this->actingAs($this->owner)->put('/projects/shop/api/edit/main/README.md', [
            'content' => "# The API\n", 'message' => 'Name it', 'target' => 'current', 'base' => $base,
        ])->assertSessionHasNoErrors();

        Http::assertSent(fn (Request $request) => $request['before'] === $base
            && $request['after'] === $this->repository->git()->resolveCommit('main')
            && $request['head_commit']['subject'] === 'Name it');
    }

    #[DataProvider('addresses')]
    public function test_a_webhook_cannot_reach_the_server_itself(string $url, bool $allowed): void
    {
        config(['hub.webhooks.allow_local' => false]);

        if (! $allowed) {
            $this->expectException(WebhookException::class);
        }

        $this->assertNotEmpty(WebhookTarget::pin($url));
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function addresses(): array
    {
        return [
            'loopback' => ['http://127.0.0.1:6379/', false],
            'a name of the loopback' => ['http://localhost/', false],
            'the loopback of IPv6' => ['http://[::1]:8080/', false],
            'the loopback, written as IPv6' => ['http://[::ffff:127.0.0.1]/', false],
            'any address of the machine' => ['http://0.0.0.0/', false],
            'the metadata of a cloud' => ['http://169.254.169.254/latest/meta-data/', false],
            'an address written as a number' => ['http://2130706433/', false],
            'another machine of the office' => ['https://192.168.1.20/hook', true],
            'a machine of the internet' => ['https://203.0.113.7/hook', true],
        ];
    }

    public function test_a_refused_address_is_reported_and_never_called(): void
    {
        config(['hub.webhooks.allow_local' => false]);
        Http::fake();
        $webhook = $this->webhook('http://127.0.0.1:9000/');

        $this->pushed([]);

        Http::assertNothingSent();
        $this->assertStringContainsString('this server itself', $webhook->fresh()->last_error);
    }

    public function test_the_page_is_for_who_manages_the_project(): void
    {
        $this->webhook(branch: 'main');

        $developer = User::factory()->create();
        $this->repository->project->addMember($developer, ProjectRole::Developer);
        $this->actingAs($developer)->get('/projects/shop/api/webhooks')->assertForbidden();

        $this->actingAs($this->owner)->get('/projects/shop/api/webhooks')->assertInertia(fn (Assert $page) => $page
            ->component('repositories/webhooks')
            ->has('webhooks', 1)
            ->where('webhooks.0.url', 'https://ci.example.test/hook')
            ->where('webhooks.0.branch', 'main')
            ->where('webhooks.0.created_by', 'Sara')
            ->missing('webhooks.0.secret'));
    }

    public function test_the_page_adds_tests_and_deletes_a_webhook(): void
    {
        Http::fake(['*' => Http::response()]);
        $this->actingAs($this->owner);

        $this->post('/projects/shop/api/webhooks', ['url' => 'nonsense', 'secret' => ''])->assertSessionHasErrors(['url', 'secret']);
        $this->post('/projects/shop/api/webhooks', ['url' => 'https://ci.example.test/hook', 'secret' => self::SECRET, 'branch' => ''])->assertSessionHasNoErrors();

        $webhook = Webhook::sole();
        $this->assertNull($webhook->branch);

        $this->post('/projects/shop/api/webhooks/'.$webhook->id.'/ping')->assertRedirect();
        Http::assertSent(fn (Request $request) => $request->hasHeader('X-Hub-Event', 'ping') && $request['repository']['full_name'] === 'shop/api');
        $this->assertSame(200, $webhook->fresh()->last_status);

        $this->delete('/projects/shop/api/webhooks/'.$webhook->id)->assertRedirect();
        $this->assertSame(0, Webhook::count());
    }
}
