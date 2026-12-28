<?php

namespace Tests\Feature;

use App\Enums\PipelineStatus;
use App\Enums\ProjectRole;
use App\Models\AccessToken;
use App\Models\PipelineRun;
use App\Models\Project;
use App\Models\Repository;
use App\Models\User;
use App\Models\Webhook;
use App\Services\Git\GitRepository;
use App\Services\PullRequests\PullRequests;
use App\Services\Webhooks\HostResolver;
use App\Services\Webhooks\WebhookAddress;
use App\Services\Webhooks\WebhookException;
use App\Services\Webhooks\WebhookSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class WebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'a-secret-of-32-characters-or-more';

    private const URL = 'https://webhooks.example.com/shop';

    private const NOTHING = '0000000000000000000000000000000000000000';

    private Repository $repository;

    /** @var array<string, list<string>> */
    private array $dns = ['webhooks.example.com' => ['93.184.215.14'], 'other.example.com' => ['93.184.215.15']];

    protected function setUp(): void
    {
        parent::setUp();

        $project = Project::factory()->create(['slug' => 'shop']);
        $this->repository = $project->repositories()->create(['name' => 'api', 'slug' => 'api']);

        GitRepository::init($this->repository->storagePath())
            ->commitFile('main', null, 'README.md', "# api\n", 'Initial commit', 'Ada', 'ada@example.test');

        $this->app->bind(HostResolver::class, fn () => new class($this->dns) extends HostResolver
        {
            public function __construct(private readonly array $dns) {}

            public function resolve(string $host): array
            {
                return $this->dns[$host] ?? [];
            }
        });
    }

    private function webhook(string $url = self::URL): Webhook
    {
        return $this->repository->webhooks()->create(['url' => $url, 'secret' => self::SECRET]);
    }

    private function member(ProjectRole $role): User
    {
        $user = User::factory()->create(['name' => 'Sara']);
        $this->repository->project->addMember($user, $role);

        return $user;
    }

    public function test_a_push_is_sent_as_github_sends_it_and_signed(): void
    {
        Http::fake(['*' => Http::response('', 202)]);
        $webhook = $this->webhook();
        $commit = (string) $this->repository->git()->resolveCommit('main');

        app(WebhookSender::class)->pushed($this->repository, $this->member(ProjectRole::Developer), [], ['refs/heads/main' => $commit]);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($commit) {
            $payload = $request->data();

            $this->assertSame(self::URL, $request->url());
            $this->assertSame(['push'], $request->header('X-GitHub-Event'));
            $this->assertSame(['push'], $request->header('X-Hub-Event'));
            $this->assertSame(['sha256='.hash_hmac('sha256', $request->body(), self::SECRET)], $request->header('X-Hub-Signature-256'));
            $this->assertSame($request->header('X-Hub-Delivery'), $request->header('X-GitHub-Delivery'));
            $this->assertSame(['application/json'], $request->header('Content-Type'));

            $this->assertSame('refs/heads/main', $payload['ref']);
            $this->assertSame([self::NOTHING, $commit, true, false], [$payload['before'], $payload['after'], $payload['created'], $payload['deleted']]);
            $this->assertSame('shop/api', $payload['repository']['full_name']);
            $this->assertSame(url('/git/shop/api.git'), $payload['repository']['clone_url']);
            $this->assertSame(['name' => 'Sara'], $payload['pusher']);
            $this->assertSame([$commit, 'Initial commit', ['name' => 'Ada']], [$payload['head_commit']['id'], $payload['head_commit']['message'], $payload['head_commit']['author']]);
            // Nobody's address leaves the server, and neither does the secret.
            $this->assertStringNotContainsString('@', $request->body());
            $this->assertStringNotContainsString(self::SECRET, $request->body());

            return true;
        });

        $webhook->refresh();
        $this->assertSame([202, null, true], [$webhook->status, $webhook->error, $webhook->delivered()]);
        $this->assertNotNull($webhook->delivered_at);
    }

    public function test_every_ref_that_moved_is_an_event_and_the_others_are_not(): void
    {
        Http::fake();
        $this->webhook();
        $this->webhook('https://other.example.com/hook');
        $commit = (string) $this->repository->git()->resolveCommit('main');

        app(WebhookSender::class)->pushed($this->repository, null,
            ['refs/heads/main' => $commit, 'refs/heads/gone' => $commit],
            ['refs/heads/main' => $commit, 'refs/tags/v1' => $commit]);

        $sent = Http::recorded()->map(fn (array $pair) => [$pair[0]->url(), $pair[0]->data()['ref'], $pair[0]->data()['deleted'], $pair[0]->data()['head_commit']['id'] ?? null])->all();

        $this->assertCount(4, $sent);
        $this->assertContains([self::URL, 'refs/tags/v1', false, $commit], $sent);
        $this->assertContains([self::URL, 'refs/heads/gone', true, null], $sent);
        $this->assertContains(['https://other.example.com/hook', 'refs/heads/gone', true, null], $sent);
    }

    public function test_a_webhook_for_one_branch_hears_of_no_other(): void
    {
        Http::fake(['*' => Http::response()]);
        $commit = (string) $this->repository->git()->resolveCommit('main');
        $this->webhook()->forceFill(['branch' => 'main'])->save();
        $this->webhook('https://other.example.com/all');

        app(WebhookSender::class)->pushed($this->repository, null, [], ['refs/heads/fix' => $commit, 'refs/tags/main' => $commit, 'refs/heads/main' => $commit]);

        $sent = Http::recorded()->map(fn (array $pair) => $pair[0]->url().' '.$pair[0]['ref'])->sort()->values()->all();
        $this->assertSame(['https://other.example.com/all refs/heads/fix', 'https://other.example.com/all refs/heads/main', 'https://other.example.com/all refs/tags/main', self::URL.' refs/heads/main'], $sent);
    }

    public function test_a_push_of_many_refs_sends_a_limited_number_of_events(): void
    {
        Http::fake();
        config(['hub.webhooks.max_refs_per_push' => 2]);
        $this->webhook();
        $commit = (string) $this->repository->git()->resolveCommit('main');

        app(WebhookSender::class)->pushed($this->repository, null, [], ['refs/heads/a' => $commit, 'refs/heads/b' => $commit, 'refs/heads/c' => $commit]);

        Http::assertSentCount(2);
    }

    public function test_a_commit_from_the_web_editor_calls_the_webhooks_after_the_answer(): void
    {
        Http::fake();
        $this->webhook();
        $before = (string) $this->repository->git()->resolveCommit('main');

        $this->actingAs($this->member(ProjectRole::Developer))->put('/projects/shop/api/edit/main/README.md', [
            'content' => "# api\n\nChanged.\n", 'message' => 'Say more', 'target' => 'current', 'base' => $before,
        ])->assertRedirect();

        $after = (string) $this->repository->git()->resolveCommit('main');

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->data()['before'] === $before && $request->data()['after'] === $after && $request->data()['ref'] === 'refs/heads/main');
    }

    public function test_a_git_push_calls_the_webhooks_once_it_is_answered(): void
    {
        Http::fake();
        $this->webhook();
        $before = (string) $this->repository->git()->resolveCommit('main');
        $user = $this->member(ProjectRole::Developer);

        // Deleting a branch is the smallest push there is: a command and no pack.
        (new Process(['git', '--git-dir', $this->repository->storagePath(), 'branch', 'old', 'main']))->mustRun();
        $command = $before.' '.self::NOTHING." refs/heads/old\0report-status";
        $body = sprintf('%04x', strlen($command) + 4).$command.'0000';

        $response = $this->call('POST', '/git/shop/api.git/git-receive-pack', server: [
            'HTTP_AUTHORIZATION' => 'Basic '.base64_encode('git:'.AccessToken::issue($user, 'test')[1]),
            'CONTENT_TYPE' => 'application/x-git-receive-pack-request',
        ], content: $body);

        $this->assertStringContainsString('unpack ok', $response->assertOk()->streamedContent());
        Http::assertNothingSent();

        $this->app->terminate();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->data()['ref'] === 'refs/heads/old' && $request->data()['deleted'] === true);
    }

    public function test_a_webhook_hears_of_what_it_asked_for(): void
    {
        Http::fake(['*' => Http::response()]);
        config(['hub.pipelines.enabled' => true]);
        $git = $this->repository->git();
        $git->commitFile('fix', (string) $git->resolveCommit('main'), 'a.txt', 'a', 'Add a', 'Ada', 'ada@example.test', true);
        $by = $this->member(ProjectRole::Developer);
        $this->webhook();
        $this->webhook('https://other.example.com/chat')->forceFill(['events' => ['pipeline', 'pull_request']])->save();
        $this->webhook('https://webhooks.example.com/main')->forceFill(['events' => ['pipeline', 'pull_request'], 'branch' => 'main'])->save();

        $pull = app(PullRequests::class)->open($this->repository, $by, ['title' => 'Add a', 'source' => 'fix', 'target' => 'main']);
        app(PullRequests::class)->review($pull, $this->member(ProjectRole::Developer), ['verdict' => 'approved']);
        $run = PipelineRun::start($this->repository, $by, ['trigger' => 'push', 'ref' => 'fix', 'ref_type' => 'branch', 'commit_sha' => $pull->head_sha, 'status' => PipelineStatus::Running]);
        $run->finish(PipelineStatus::Passed);

        $sent = Http::recorded()->map(fn (array $pair) => [parse_url($pair[0]->url(), PHP_URL_HOST), $pair[0]->header('X-Hub-Event')[0], $pair[0]['action']])->all();
        $this->assertSame([
            ['other.example.com', 'pull_request', 'opened'], ['webhooks.example.com', 'pull_request', 'opened'],
            ['other.example.com', 'pull_request', 'reviewed'], ['webhooks.example.com', 'pull_request', 'reviewed'],
            ['other.example.com', 'pipeline', 'finished'],
        ], $sent);
        $this->assertSame(['ref' => 'fix', 'sha' => $pull->head_sha], Http::recorded()[0][0]['pull_request']['head']);
        $this->assertSame('passed', Http::recorded()->last()[0]['pipeline']['status']);
    }

    public function test_what_goes_wrong_is_kept_in_words(): void
    {
        $webhook = $this->webhook();

        Http::fake(['*' => Http::response('nope', 401)]);
        app(WebhookSender::class)->ping($webhook);
        $webhook->refresh();
        $this->assertSame([401, null, false], [$webhook->status, $webhook->error, $webhook->delivered()]);
        Http::assertSent(fn (Request $request) => $request->header('X-GitHub-Event') === ['ping']);

        $gone = $this->webhook('https://not-there.example.com/hook');
        app(WebhookSender::class)->ping($gone);
        $this->assertSame([null, 'The host name does not resolve.'], [$gone->refresh()->status, $gone->error]);
    }

    public function test_a_webhook_deleted_while_it_is_called_stays_deleted(): void
    {
        $webhook = $this->webhook();
        Http::fake(function () use ($webhook) {
            $webhook->delete();

            return Http::response();
        });

        app(WebhookSender::class)->ping($webhook);

        $this->assertSame(0, Webhook::count());
    }

    #[DataProvider('refusedAddresses')]
    public function test_addresses_hub_does_not_call(string $url): void
    {
        $this->dns += [
            'inside.example.com' => ['10.0.0.5'],
            'both.example.com' => ['93.184.215.14', '127.0.0.1'],
            'six.example.com' => ['::1'],
        ];

        $this->expectException(WebhookException::class);
        app(WebhookAddress::class)->resolve($url);
    }

    public static function refusedAddresses(): array
    {
        return array_map(fn (string $url) => [$url], [
            'http://webhooks.example.com/shop', 'ftp://webhooks.example.com', 'webhooks.example.com/shop', 'https://', 'file:///etc/passwd',
            'https://user:password@webhooks.example.com/', 'https://webhooks.example.com\\@10.0.0.1/', 'https://webhooks.example.com./',
            'https://localhost/', 'https://api.localhost/', 'https://127.0.0.1/', 'https://10.1.2.3/', 'https://192.168.1.1/', 'https://172.16.0.1/',
            'https://169.254.169.254/latest/meta-data/', 'https://100.64.0.1/', 'https://0.0.0.0/', 'https://224.0.0.1/',
            'https://[::1]/', 'https://[fe80::1]/', 'https://[fd00::1]/', 'https://[::ffff:127.0.0.1]/', 'https://[64:ff9b::7f00:1]/', 'https://[2002:7f00:1::]/',
            'https://inside.example.com/', 'https://both.example.com/', 'https://six.example.com/', 'https://not-there.example.com/',
        ]);
    }

    public function test_the_call_goes_to_the_address_that_was_checked(): void
    {
        $this->assertSame(['host' => 'webhooks.example.com', 'port' => 8443, 'addresses' => ['93.184.215.14']], app(WebhookAddress::class)->resolve('https://WEBHOOKS.example.com:8443/shop'));
        $this->assertSame(['host' => '2606:4700::1111', 'port' => 443, 'addresses' => ['2606:4700::1111']], app(WebhookAddress::class)->resolve('https://[2606:4700::1111]/'));

        config(['hub.webhooks.allow_private' => true]);
        $this->assertSame(['host' => '10.0.0.5', 'port' => 80, 'addresses' => ['10.0.0.5']], app(WebhookAddress::class)->resolve('http://10.0.0.5/hook'));
    }

    /**
     * The same call without a fake: a small server that writes down what it
     * gets, under a name only the pinned address can reach.
     */
    public function test_a_real_server_gets_the_call(): void
    {
        $directory = $this->makeServer(<<<'PHP'
            <?php
            file_put_contents(__DIR__.'/got.json', json_encode(['body' => file_get_contents('php://input'), 'signature' => $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? null, 'host' => $_SERVER['HTTP_HOST'], 'uri' => $_SERVER['REQUEST_URI']]));
            if ($_SERVER['REQUEST_URI'] === '/moved') { header('Location: /elsewhere', true, 302); exit; }
            if ($_SERVER['REQUEST_URI'] === '/endless') { while (true) { echo str_repeat('x', 65536); flush(); } }
            http_response_code(202);
            PHP);
        config(['hub.webhooks.allow_private' => true, 'hub.webhooks.timeout' => 5]);
        $this->dns['receiver.test'] = ['127.0.0.1'];
        $port = $directory['port'];

        $webhook = $this->webhook("http://receiver.test:{$port}/shop");
        app(WebhookSender::class)->ping($webhook);

        $got = json_decode((string) file_get_contents($directory['path'].'/got.json'), true);
        $this->assertSame([202, null], [$webhook->refresh()->status, $webhook->error]);
        $this->assertSame('sha256='.hash_hmac('sha256', $got['body'], self::SECRET), $got['signature']);
        $this->assertSame(["receiver.test:{$port}", '/shop'], [$got['host'], $got['uri']]);

        // A redirect is an answer, not a place to go.
        $moved = $this->webhook("http://receiver.test:{$port}/moved");
        app(WebhookSender::class)->ping($moved);
        $this->assertSame([302, false], [$moved->refresh()->status, $moved->delivered()]);
        $this->assertSame('/moved', json_decode((string) file_get_contents($directory['path'].'/got.json'), true)['uri']);

        $endless = $this->webhook("http://receiver.test:{$port}/endless");
        app(WebhookSender::class)->ping($endless);
        $this->assertSame([null, 'The answer was too long.'], [$endless->refresh()->status, $endless->error]);
    }

    /**
     * @return array{path: string, port: int}
     */
    private function makeServer(string $code): array
    {
        $path = sys_get_temp_dir().'/hub-receiver-'.bin2hex(random_bytes(8));
        mkdir($path);
        file_put_contents($path.'/index.php', $code);

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        $server = new Process([PHP_BINARY, '-S', '127.0.0.1:'.$port, $path.'/index.php'], $path);
        $server->start();
        $this->beforeApplicationDestroyed(function () use ($server, $path) {
            $server->stop(0);
            array_map(unlink(...), [$path.'/index.php', ...glob($path.'/got.json')]);
            rmdir($path);
        });

        for ($try = 0; $try < 50 && ! @fsockopen('127.0.0.1', $port); $try++) {
            usleep(100_000);
        }

        return ['path' => $path, 'port' => $port];
    }

    public function test_the_secret_is_encrypted_and_never_shown(): void
    {
        $owner = $this->member(ProjectRole::Owner);

        $this->actingAs($owner)->post('/projects/shop/api/integrations/webhooks', ['url' => self::URL, 'secret' => self::SECRET])
            ->assertRedirect('/projects/shop/api/integrations')->assertSessionHasNoErrors();

        $this->assertStringNotContainsString(self::SECRET, DB::table('webhooks')->sole()->secret);
        $this->assertSame(self::SECRET, Webhook::sole()->secret);

        $response = $this->get('/projects/shop/api/integrations')->assertOk()->assertInertia(fn ($page) => $page
            ->component('repositories/integrations')
            ->where('webhooks.0.url', self::URL)
            ->where('webhooks.0.created_by', 'Sara')
            ->where('webhooks.0.delivered', null)
            ->missing('webhooks.0.secret'));

        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
    }

    public function test_an_address_or_a_secret_that_will_not_do_is_said_at_once(): void
    {
        $this->actingAs($this->member(ProjectRole::Maintainer));
        $path = '/projects/shop/api/integrations/webhooks';

        $this->post($path, ['url' => 'http://webhooks.example.com', 'secret' => self::SECRET])->assertSessionHasErrors(['url' => 'The address must start with https://.']);
        $this->post($path, ['url' => 'https://127.0.0.1/', 'secret' => self::SECRET])->assertSessionHasErrors('url');
        $this->post($path, ['url' => self::URL, 'secret' => 'short'])->assertSessionHasErrors('secret');
        // The DNS may come after.
        $this->post($path, ['url' => 'https://not-there.example.com/', 'secret' => self::SECRET])->assertSessionHasNoErrors();
        $this->post($path, ['url' => 'https://not-there.example.com/', 'secret' => self::SECRET])->assertSessionHasErrors(['url' => 'This repository already calls this address.']);

        $this->assertSame(1, Webhook::count());
    }

    public function test_only_owners_and_maintainers_reach_the_integrations(): void
    {
        $webhook = $this->webhook();
        $page = '/projects/shop/api/integrations';

        foreach ([[$this->member(ProjectRole::Developer), 403], [$this->member(ProjectRole::Reporter), 403], [User::factory()->create(), 404]] as [$user, $status]) {
            $this->actingAs($user);
            $this->get($page)->assertStatus($status);
            $this->post($page.'/webhooks', [])->assertStatus($status);
            $this->post($page.'/deploy-tokens', [])->assertStatus($status);
            $this->post($page.'/webhooks/'.$webhook->id.'/ping')->assertStatus($status);
            $this->delete($page.'/webhooks/'.$webhook->id)->assertStatus($status);
        }

        $this->assertSame(1, Webhook::count());

        // Of another repository of the same project: not this one's to delete.
        $this->repository->project->repositories()->create(['name' => 'web', 'slug' => 'web']);
        $this->actingAs($this->member(ProjectRole::Owner))->delete('/projects/shop/web/integrations/webhooks/'.$webhook->id)->assertNotFound();
        $this->delete($page.'/webhooks/'.$webhook->id)->assertRedirect($page);
        $this->assertSame(0, Webhook::count());
    }
}
