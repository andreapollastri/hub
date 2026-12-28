<?php

namespace Tests\Feature\Deployments;

use App\Enums\AuditAction;
use App\Enums\DeploymentStatus;
use App\Enums\ProjectRole;
use App\Models\AuditEvent;
use App\Models\Notice;
use App\Models\Server;
use App\Models\User;
use App\Services\Deployments\Environments;
use App\Services\PullRequests\PullRequests;
use App\Services\Webhooks\HostResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\WithServers;
use Tests\TestCase;

class PagesTest extends TestCase
{
    use RefreshDatabase, WithServers;

    private const PRODUCTION = "production:\n  target: cipi://prod-01/shop\n";

    private const ASKS = self::PRODUCTION."  approval: required\n";

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpServers();
        $this->url = '/projects/'.$this->repository->fullName().'/deployments';
    }

    private function in(ProjectRole $role): User
    {
        $user = User::factory()->create(['name' => $role->label()]);
        $this->project->addMember($user, $role);

        return $user;
    }

    public function test_the_page_says_what_is_live_what_waits_and_what_came_before(): void
    {
        $first = $this->deploySection(self::ASKS);
        $this->pipeline($first);
        $this->work();
        $this->post($this->url.'/1/approve')->assertRedirect('/login');
        $this->actingAs($this->owner)->post($this->url.'/1/approve')->assertRedirect();
        $this->work();
        $this->commit('main', 'next.php', "<?php\n", 'The next one');
        $this->pipeline($this->repository->git()->branchCommit('main'));
        $this->work();

        $this->get($this->url)->assertOk()->assertInertia(fn (Assert $page) => $page->component('repositories/deployments')
            ->has('environments', 1)
            ->where('environments.0.name', 'production')
            ->where('environments.0.domain', 'shop.example.com')
            ->where('environments.0.approval', true)
            ->where('environments.0.live.commit.sha', $first)
            ->where('environments.0.live.behind', 1)
            ->where('environments.0.live.number', 1)
            ->where('environments.0.latest.number', 2)
            ->where('environments.0.latest.status', 'waiting')
            ->where('environments.0.back_to', null)
            ->has('deployments', 2)
            ->where('deployments.1.decided_by', $this->owner->name)
            ->where('deployments.1.release', '1'));

        $this->get('/deployments')->assertOk()->assertInertia(fn (Assert $page) => $page->component('deployments/index')
            ->has('repositories', 1)->has('waiting', 1)->where('waiting.0.mine', true)->where('waiting.0.repository', $this->repository->fullName()));

        $this->get($this->url.'/1')->assertOk()->assertInertia(fn (Assert $page) => $page->component('deployments/show')
            ->where('deployment.status', 'succeeded')
            ->where('deployment.site', 'https://shop.example.com')
            ->where('deployment.steps.2.key', 'approval')
            ->where('deployment.steps.4.key', 'deploy')
            ->where('deployment.steps.4.log', fn (string $log) => str_contains($log, 'All good')));

        // The page of the run says where its commit went
        $this->get('/projects/'.$this->repository->fullName().'/pipelines/1')->assertInertia(fn (Assert $page) => $page->has('run.deployments', 1)->where('run.deployments.0.environment', 'production'));
    }

    public function test_every_role_does_what_it_may_and_strangers_find_nothing(): void
    {
        $this->pipeline($this->deploySection(self::ASKS));
        $this->work();
        $pages = [$this->url, $this->url.'/1'];
        $actions = [
            ['post', '', ['environment' => 'production', 'ref' => 'main']], ['post', '/1/cancel', []], ['post', '/environments/production/check', []],
            ['post', '/1/approve', []], ['post', '/1/reject', []], ['put', '/environments/production', ['paused' => true]],
            ['post', '/environments/production/application', ['domain' => 'shop.example.com']], ['post', '/environments/production/rollback', []],
        ];

        $stranger = User::factory()->create();
        foreach ($pages as $page) {
            $this->actingAs($stranger)->get($page)->assertNotFound();
        }
        foreach ($actions as [$method, $path, $data]) {
            $this->actingAs($stranger)->{$method}($this->url.$path, $data)->assertNotFound();
        }

        $reporter = $this->in(ProjectRole::Reporter);
        $this->actingAs($reporter)->get($pages[1])->assertOk();
        foreach ($actions as [$method, $path, $data]) {
            $this->actingAs($reporter)->{$method}($this->url.$path, $data)->assertForbidden();
        }

        foreach (array_slice($actions, 3) as [$method, $path, $data]) {
            $this->actingAs($this->developer)->{$method}($this->url.$path, $data)->assertForbidden();
        }
        $this->assertSame([DeploymentStatus::Waiting, null], [$this->last()->status, $this->environment()->paused_at]);

        $this->actingAs($this->developer)->post($this->url.'/1/cancel')->assertRedirect();
        $this->assertSame(DeploymentStatus::Canceled, $this->last()->status);
        $this->actingAs($this->owner)->get('/deployments?project=nobody-has-it')->assertOk();
        $this->actingAs($this->owner)->get($this->url.'/99')->assertNotFound();
    }

    public function test_a_developer_deploys_by_hand_and_goes_back_where_nobody_is_asked(): void
    {
        $first = $this->deploySection(self::PRODUCTION);
        $this->pipeline($first);
        $this->work();
        $second = $this->commit('main', 'next.php', "<?php\n", 'The next one');
        $this->pipeline($second);
        $this->work();

        $this->actingAs($this->developer)->get($this->url)->assertInertia(fn (Assert $page) => $page->where('environments.0.back_to.release', '1'));
        $this->post($this->url.'/environments/production/rollback')->assertRedirect($this->url.'/3');
        $this->work();
        $this->assertSame([$first, 'rollback'], [$this->cipi->live('shop'), $this->last()->kind->value]);

        $this->post($this->url, ['environment' => 'production', 'ref' => 'nothing'])->assertSessionHasErrors('ref');
        $this->post($this->url, ['environment' => 'production', 'ref' => $second])->assertRedirect($this->url.'/4');
        $this->work();
        $this->assertSame($second, $this->cipi->live('shop'));
    }

    public function test_an_environment_is_paused_and_asks_whatever_the_file_says(): void
    {
        $commit = $this->deploySection(self::PRODUCTION);
        $this->actingAs($this->owner)->put($this->url.'/environments/production', ['paused' => true, 'why' => 'The sales are on'])->assertRedirect();
        $this->pipeline($commit);
        $this->work(5);

        $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('environments.0.paused.why', 'The sales are on')->where('environments.0.paused.by', $this->owner->name)->where('environments.0.latest.status', 'queued'));
        $this->get($this->url.'/1')->assertInertia(fn (Assert $page) => $page->where('deployment.paused', true)->where('deployment.cancelable', true));
        $this->put($this->url.'/environments/production', ['paused' => false, 'always_ask' => true])->assertRedirect();
        $this->assertSame([null, true], [$this->environment()->paused_at, $this->environment()->always_ask]);
        $this->assertGreaterThan(0, AuditEvent::where('action', AuditAction::EnvironmentChanged)->count());
    }

    public function test_the_application_an_environment_names_is_created_from_its_page(): void
    {
        $this->deploySection("production:\n  target: cipi://prod-01/newshop\n");
        app(Environments::class)->look($this->environment());
        $this->actingAs($this->owner)->get($this->url)->assertInertia(fn (Assert $page) => $page->where('environments.0.missing', true)->where('environments.0.error', 'There is no application called newshop on prod-01.'));

        $this->post($this->url.'/environments/production/application', ['domain' => 'not a domain'])->assertSessionHasErrors('domain');
        $this->post($this->url.'/environments/production/application', ['domain' => 'new.example.com', 'php' => '8.4'])->assertSessionHasNoErrors();
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('environments.0.creating', true));
        $this->assertStringNotContainsString('very-secret', (string) json_encode($this->environment()->getAttributes()));
    }

    public function test_a_repository_that_deploys_nothing_says_how_to_begin(): void
    {
        $this->actingAs($this->owner)->get($this->url)->assertOk()->assertInertia(fn (Assert $page) => $page->has('environments', 0)->where('servers', ['prod-01']));
        $this->actingAs($this->developer)->get($this->url)->assertInertia(fn (Assert $page) => $page->where('servers', []));
        $this->get('/deployments')->assertInertia(fn (Assert $page) => $page->has('repositories', 0));
    }

    public function test_a_pull_request_shows_its_preview(): void
    {
        $this->cipi->app('staging', $this->repository->cloneUrl());
        $this->deploySection("previews:\n  target: cipi://prod-01/staging\n  on: pull_request\n");
        $head = $this->commit('feature', 'a.php', "<?php\n", 'A page');
        $pull = app(PullRequests::class)->open($this->repository, $this->developer, ['title' => 'A page', 'source' => 'feature', 'target' => 'main']);
        $page = '/projects/'.$this->repository->fullName().'/pulls/'.$pull->number;
        $this->actingAs($this->developer)->get($page)->assertInertia(fn (Assert $page) => $page->where('preview', null));

        $this->pipeline($head, 'feature');
        $this->get($page)->assertInertia(fn (Assert $page) => $page->where('preview.url', null)->where('preview.latest.status', 'checking'));
        $this->work();
        $this->get($page)->assertInertia(fn (Assert $page) => $page->where('preview.url', 'https://staging-hub-pull-'.$pull->number.'.example.com')->where('preview.current', true));
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('environments.0.pulls', true)->where('environments.0.previews.0.number', $pull->number));
    }

    public function test_servers_belong_to_the_administrators_and_their_tokens_to_nobody(): void
    {
        $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/servers')->assertForbidden();
        $this->post('/servers', [])->assertForbidden();
        $this->delete('/servers/'.$this->server->id)->assertForbidden();

        $this->owner->forceFill(['is_admin' => true])->save();
        $this->deploySection(self::PRODUCTION);
        $page = $this->get('/servers')->assertOk()->assertInertia(fn (Assert $page) => $page->component('server/servers')->has('servers', 1)->where('servers.0.environments.0.repository', $this->repository->fullName())->where('servers.0.all_projects', true));
        $this->assertStringNotContainsString('cipi-token', $page->getContent());

        $this->post($this->url('check'))->assertRedirect();
        $this->assertSame('6.2.0', $this->server->fresh()->version);
        $this->put($this->url(), ['url' => 'https://cipi.example.test', 'all_projects' => false, 'projects' => []])->assertSessionHasNoErrors();
        $this->assertFalse($this->server->fresh()->isOpenTo($this->project));
        $this->delete($this->url())->assertRedirect();
        $this->assertSame(0, Server::count());
    }

    private function url(string $what = ''): string
    {
        return rtrim('/servers/'.$this->server->id.'/'.$what, '/');
    }

    public function test_who_can_say_yes_is_told_and_who_sent_it_hears_when_it_fails(): void
    {
        config(['mail.default' => 'array']);
        $this->deploySection(self::ASKS);
        Notice::query()->delete();
        $this->pipeline($this->repository->git()->branchCommit('main'));
        $this->work();

        $heard = fn () => Notice::with('user')->orderBy('id')->get()->map(fn (Notice $notice) => [$notice->user->name, $notice->item['title']])->all();
        $this->assertEqualsCanonicalizing([[$this->owner->name, 'production waits for your approval'], [$this->maintainer->name, 'production waits for your approval']], $heard());
        $this->assertSame(url($this->url.'/1'), Notice::first()->item['url']);

        Notice::query()->delete();
        $this->cipi->fails['deploy'] = true;
        $this->actingAs($this->owner)->post($this->url.'/1/approve');
        $this->work();
        $failed = 'Deployment to production failed';
        $this->assertSame(DeploymentStatus::Failed, $this->last()->status);
        $this->assertEqualsCanonicalizing([[$this->owner->name, $failed], [$this->maintainer->name, $failed], [$this->developer->name, $failed]], $heard());

        // Saying no is an answer for who asked, and not for who said it
        Notice::query()->delete();
        $this->actingAs($this->developer)->post($this->url, ['environment' => 'production', 'ref' => 'main']);
        $this->work();
        Notice::query()->delete();
        $this->actingAs($this->owner)->post($this->url.'/2/reject', ['note' => 'After the holidays']);
        $this->assertSame([[$this->developer->name, 'Deployment to production rejected']], $heard());
        $this->assertSame('After the holidays', Notice::first()->item['quote']);
    }

    public function test_a_webhook_hears_of_the_deployments_it_asked_for(): void
    {
        // No name is looked up on the network
        $this->mock(HostResolver::class, fn ($resolver) => $resolver->shouldReceive('resolve')->andReturn(['93.184.215.14']));
        $this->deploySection(self::PRODUCTION);
        $this->repository->webhooks()->make(['url' => 'https://chat.example.com/hub', 'secret' => 'secret', 'events' => ['deployment']])->save();
        Http::fake(['chat.example.com/*' => Http::response()]);
        $this->pipeline($this->repository->git()->branchCommit('main'));
        $this->work();

        $sent = Http::recorded(fn ($request) => str_contains($request->url(), 'chat.example.com'))->map(fn (array $pair) => [$pair[0]->header('X-Hub-Event')[0], $pair[0]['action'], $pair[0]['deployment']['status'], $pair[0]['deployment']['environment']])->values()->all();
        $this->assertSame([['deployment', 'started', 'running', 'production'], ['deployment', 'finished', 'succeeded', 'production']], $sent);
    }
}
