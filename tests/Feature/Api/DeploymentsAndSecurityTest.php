<?php

namespace Tests\Feature\Api;

use App\Enums\DeploymentStatus;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FakeCipi;
use Tests\Concerns\WithApi;
use Tests\Concerns\WithServers;
use Tests\TestCase;

class DeploymentsAndSecurityTest extends TestCase
{
    use RefreshDatabase, WithApi, WithServers;

    private const R = 'repositories/shop/api';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpServers();
    }

    public function test_a_deployment_is_started_approved_and_rolled_back(): void
    {
        $first = $this->deploySection("production:\n  on: manual\n  approval: true\n  target: cipi://prod-01/shop\n");
        $this->pipeline($first);

        $this->api($this->reporter, 'POST', self::R.'/deployments', ['environment' => 'production', 'ref' => 'main'])->assertForbidden();
        $this->api($this->developer, 'POST', self::R.'/deployments', ['environment' => 'nope', 'ref' => 'main'])->assertNotFound()->assertJsonPath('message', 'There is no such environment.');
        $this->api($this->developer, 'POST', self::R.'/deployments', ['environment' => 'production', 'ref' => 'main'])->assertCreated()->assertJsonPath('data.number', 1)->assertJsonPath('data.commit.sha', $first);
        $this->work();
        $this->api($this->reporter, 'GET', self::R.'/deployments/1')->assertOk()->assertJsonPath('data.status', 'waiting');

        $this->api($this->developer, 'POST', self::R.'/deployments/1/approve')->assertForbidden();
        $this->api($this->maintainer, 'POST', self::R.'/deployments/1/approve')->assertOk()->assertJsonPath('data.decided_by', 'Maintainer');
        $this->work();
        $answer = $this->api($this->reporter, 'GET', self::R.'/deployments/1')->assertJsonPath('data.status', 'succeeded')->assertJsonPath('data.html_url', url('/projects/shop/api/deployments/1'));
        $this->assertIsString($answer->json('data.steps.0.at'));

        // Another one, which is refused
        $this->pipeline($this->commit('main', 'b.php', "<?php\n", 'Next'));
        $this->api($this->developer, 'POST', self::R.'/deployments', ['environment' => 'production', 'ref' => 'main'])->assertCreated();
        $this->work();
        $this->api($this->maintainer, 'POST', self::R.'/deployments/2/reject', ['note' => 'Not on a Friday'])->assertOk()->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.note', 'Not on a Friday');
        $this->api($this->maintainer, 'POST', self::R.'/deployments/2/cancel')->assertUnprocessable();

        $this->api($this->developer, 'POST', self::R.'/deployments', ['environment' => 'production', 'ref' => 'main'])->assertCreated();
        $this->work();
        $this->api($this->maintainer, 'POST', self::R.'/deployments/3/approve')->assertOk();
        $this->work();
        $this->assertSame(DeploymentStatus::Succeeded, $this->last()->status);
        $this->api($this->maintainer, 'POST', self::R.'/environments/production/rollback')->assertCreated()->assertJsonPath('data.kind', 'rollback');

        $this->api($this->reporter, 'GET', self::R.'/deployments?status=succeeded&environment=production')->assertJsonCount(2, 'data');
        $this->api($this->reporter, 'GET', self::R.'/deployments?status=nonsense')->assertJsonValidationErrors('status');
    }

    public function test_environments_are_read_and_paused(): void
    {
        $this->deploySection("production:\n  target: cipi://prod-01/shop\n");
        $this->api($this->reporter, 'GET', self::R.'/environments')->assertOk()->assertJsonPath('data.0.name', 'production')->assertJsonPath('data.0.app', 'shop');
        $this->api($this->reporter, 'GET', 'environments')->assertJsonPath('data.0.repository', 'shop/api');
        $this->api(User::factory()->create(), 'GET', 'environments')->assertJsonCount(0, 'data');

        $this->api($this->developer, 'PUT', self::R.'/environments/production', ['paused' => true])->assertForbidden();
        $this->assertNotNull($this->api($this->maintainer, 'PUT', self::R.'/environments/production', ['paused' => true, 'why' => 'Sales'])->assertOk()->json('data.paused'));
        $this->api($this->developer, 'POST', self::R.'/environments/production/check')->assertOk()->assertJsonPath('data.error', null);
        $this->api($this->developer, 'POST', self::R.'/environments/nope/check')->assertNotFound();
    }

    public function test_an_administrator_adds_a_server_and_its_token_never_comes_out(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        FakeCipi::start('https://staging.example.test', 'staging-token', fn () => null);

        $input = ['name' => 'stg-01', 'url' => 'https://staging.example.test', 'token' => 'staging-token', 'projects' => ['shop']];
        $this->fullApi($admin, 'POST', 'server/cipi', ['projects' => ['nope']] + $input)->assertJsonValidationErrors('projects');
        $id = $this->fullApi($admin, 'POST', 'server/cipi', $input)->assertCreated()->assertJsonPath('data.projects', ['shop'])->assertJsonPath('data.error', null)->assertDontSee('staging-token')->json('data.id');
        $this->fullApi($admin, 'PUT', 'server/cipi/'.$id, ['all_projects' => true])->assertOk()->assertJsonPath('data.all_projects', true)->assertJsonPath('data.url', 'https://staging.example.test')->assertJsonPath('data.error', null);
        $this->fullApi($admin, 'POST', 'server/cipi/'.$id.'/check')->assertOk();
        $this->fullApi($admin, 'GET', 'server/cipi')->assertJsonCount(2, 'data');
        $this->fullApi($admin, 'DELETE', 'server/cipi/'.$id)->assertNoContent();
        $this->assertNull(Server::find($id));
    }

    public function test_the_problems_of_security_are_read_and_dismissed(): void
    {
        $this->commit('main', 'app/Orders.php', "<?php\n\nreturn DB::select(\"select * from orders where id = {\$request->id}\");\n", 'Orders');

        $print = $this->api($this->reporter, 'GET', self::R.'/security/findings')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.rule', 'sql-request')->json('data.0.fingerprint');
        $this->api($this->reporter, 'GET', 'security/findings')->assertJsonPath('data.0.repository', 'shop/api');
        $this->api(User::factory()->create(), 'GET', 'security/findings')->assertJsonCount(0, 'data');
        $state = $this->api($this->reporter, 'GET', self::R.'/security')->assertJsonPath('data.refuse_secrets', true)->assertJsonPath('data.scan.running', false)->json('data.open');
        $this->assertSame(1, array_sum($state));

        $this->api($this->developer, 'PUT', self::R.'/security/findings/'.$print, ['reason' => 'false'])->assertForbidden();
        $this->api($this->maintainer, 'PUT', self::R.'/security/findings/'.$print, ['reason' => 'because'])->assertJsonValidationErrors('reason');
        $this->api($this->maintainer, 'PUT', self::R.'/security/findings/'.$print, ['reason' => 'false', 'note' => 'An integer'])->assertOk()->assertJsonPath('data.state', 'dismissed')->assertJsonPath('data.decided_by', 'Maintainer');
        $this->api($this->reporter, 'GET', self::R.'/security/findings')->assertJsonCount(0, 'data');
        $this->api($this->reporter, 'GET', self::R.'/security/findings?state=dismissed')->assertJsonCount(1, 'data');
        $this->api($this->maintainer, 'DELETE', self::R.'/security/findings/'.$print)->assertJsonPath('data.state', 'open');

        $this->api($this->developer, 'PUT', self::R.'/security', ['refuse_secrets' => false])->assertForbidden();
        $this->api($this->maintainer, 'PUT', self::R.'/security', ['refuse_secrets' => false])->assertJsonPath('data.refuse_secrets', false);
        $this->api($this->reporter, 'POST', self::R.'/security/scan')->assertForbidden();
        $this->api($this->developer, 'POST', self::R.'/security/scan')->assertStatus(202);
    }
}
