<?php

namespace Tests\Feature\Deployments;

use App\Enums\AuditAction;
use App\Models\AuditEvent;
use App\Models\Server;
use App\Models\User;
use App\Services\Deployments\Environments;
use App\Services\Deployments\Servers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\FakeCipi;
use Tests\Concerns\WithServers;
use Tests\TestCase;

class ServersTest extends TestCase
{
    use RefreshDatabase, WithServers;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpServers();
        $this->admin = User::factory()->create(['name' => 'Root']);
        $this->admin->forceFill(['is_admin' => true])->save();
    }

    /** @param  array<string, mixed>  $input */
    private function add(array $input = []): Server
    {
        return app(Servers::class)->save(null, $input + ['name' => 'stg-01', 'url' => 'https://staging.example.test/api/', 'token' => 'staging-token', 'projects' => [$this->project->id]], $this->admin);
    }

    public function test_a_server_is_added_tried_and_told_where_to_say_what_happens(): void
    {
        $cipi = FakeCipi::start('https://staging.example.test', 'staging-token', fn () => null);
        $server = $this->add();

        $this->assertSame(['https://staging.example.test', '6.2.0', null, true], [$server->url, $server->version, $server->error, $server->tells]);
        $this->assertSame([url('/cipi/'.$server->key), $server->webhook_secret], [$cipi->channel['url'], $cipi->channel['secret']]);
        $this->assertStringNotContainsString('staging-token', (string) DB::table('servers')->where('id', $server->id)->value('token'));
        $this->assertSame(['stg-01', ['address' => 'https://staging.example.test', 'projects' => 'shop']], [AuditEvent::firstWhere('action', AuditAction::ServerAdded)->subject, AuditEvent::firstWhere('action', AuditAction::ServerAdded)->details]);

        app(Servers::class)->remove($server, $this->admin);
        $this->assertNull($cipi->channel);
    }

    public function test_a_token_that_is_not_taken_is_said_and_can_be_changed(): void
    {
        FakeCipi::start('https://staging.example.test', 'another-token', fn () => null);
        $server = $this->add();
        $this->assertSame(['The server does not accept the token of Hub. Make a new one there and give it to Hub.', false], [$server->error, $server->tells]);

        app(Servers::class)->save($server, ['url' => $server->url, 'token' => 'another-token'], $this->admin);
        $this->assertNull($server->fresh()->error);
    }

    public function test_the_token_of_a_server_is_not_sent_to_another_address(): void
    {
        $this->expectExceptionObject(ValidationException::withMessages(['token' => 'The address is another one: write the token of that server too.']));
        app(Servers::class)->save($this->server, ['url' => 'https://elsewhere.example.test'], $this->admin);
    }

    public function test_only_an_address_a_token_can_be_sent_to_is_taken(): void
    {
        foreach (['http://cipi.example.com', 'ftp://cipi.example.com', 'https://user:pass@cipi.example.com', 'https://cipi.example.com/?a=b', 'cipi.example.com', 'https://cipi.example.com/other/path'] as $url) {
            try {
                $this->add(['url' => $url]);
                $this->fail($url.' was taken.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('url', $e->errors(), $url);
            }
        }

        FakeCipi::start('http://10.0.0.4:8080', 'staging-token', fn () => null);
        $this->assertSame('http://10.0.0.4:8080', $this->add(['url' => 'http://10.0.0.4:8080'])->url);
    }

    public function test_a_signed_word_from_the_server_makes_hub_look(): void
    {
        $this->pipeline($this->deploySection("production:\n  target: cipi://prod-01/shop\n"));
        $this->work();
        $this->cipi->apps['shop']['branch'] = 'main';
        $this->commit('main', 'b.php', "<?php\n", 'Second');
        $this->cipi->deployByHand('shop');
        $body = (string) json_encode(['server' => 'prod', 'trigger' => 'deploy_success', 'subject' => 'Cipi deploy succeeded: shop', 'body' => 'x', 'ts' => time()]);
        $send = fn (string $secret) => $this->call('POST', '/cipi/'.$this->server->key, server: ['HTTP_X_CIPI_SIGNATURE' => 'sha256='.hash_hmac('sha256', $body, $secret), 'CONTENT_TYPE' => 'application/json'], content: $body);

        $send('guess')->assertNotFound();
        $this->call('POST', '/cipi/nobody', content: $body)->assertNotFound();
        $this->assertSame('1', $this->environment()->live_release);

        $send($this->server->webhook_secret)->assertNoContent();
        $this->assertSame('2', $this->environment()->live_release);
        $this->assertNotNull($this->server->fresh()->heard_at);
    }

    public function test_an_application_is_made_from_hub_for_the_repository_that_names_it(): void
    {
        $this->deploySection("production:\n  target: cipi://prod-01/api-live\n");
        $environments = app(Environments::class);
        $environment = $this->environment();
        $this->assertSame('There is no application called api-live on prod-01.', $environments->look($environment));

        $environments->createApp($environment, ['domain' => 'api.example.com', 'php' => '8.4', 'database' => 'mariadb'], $this->maintainer);
        $this->assertNotNull($environment->fresh()->app_job);
        $this->artisan('hub:deployments');
        $this->artisan('hub:deployments');

        $environment->refresh();
        $this->assertSame([null, null, 'api.example.com', 'hub/production'], [$environment->app_job, $environment->app_error, $environment->app['domain'], $environment->app['branch']]);
        $this->assertSame($this->repository->cloneUrl(), $this->cipi->apps['api-live']['repository']);
        $this->assertStringNotContainsString('very-secret', (string) json_encode($environment->getAttributes()));
    }

    public function test_the_address_of_a_repository_in_all_the_ways_to_write_it(): void
    {
        foreach (['https://localhost/git/shop/api.git', 'http://localhost:8000/git/shop/api', 'https://x:token@localhost/git/shop/api.git', 'ssh://git@localhost:2222/shop/api.git', 'git@localhost:shop/api.git'] as $address) {
            $this->assertTrue(Environments::isFrom($address, $this->repository), $address);
        }

        foreach (['https://github.com/shop/api.git', 'https://localhost/git/shop/other.git', 'https://localhost.example.com/git/shop/api.git', '', 'shop/api'] as $address) {
            $this->assertFalse(Environments::isFrom($address, $this->repository), $address);
        }
    }
}
