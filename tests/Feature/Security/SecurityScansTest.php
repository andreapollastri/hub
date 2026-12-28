<?php

namespace Tests\Feature\Security;

use App\Enums\AuditAction;
use App\Enums\ProjectRole;
use App\Models\AuditEvent;
use App\Models\Notice;
use App\Models\Project;
use App\Models\PullRequest;
use App\Models\SecurityFinding;
use App\Models\SecurityScan;
use App\Models\User;
use App\Services\Git\BranchRules;
use App\Services\PullRequests\PullRequests;
use App\Services\PullRequests\Readiness;
use App\Services\Security\SecurityScans;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\WithBranches;
use Tests\Concerns\WithPackages;
use Tests\TestCase;

class SecurityScansTest extends TestCase
{
    use RefreshDatabase, WithBranches, WithPackages;

    private const RISKY = "<?php\n\nreturn DB::select(\"select * from orders where id = {\$request->id}\");\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPackages();
        $this->setUpBranches();
        config(['hub.security.advisories' => true]);
    }

    private function key(string $end = ''): string
    {
        return 'sk_'.'live_aZ3kP9xQ7mN2vB8cR5tY1wL6'.$end;
    }

    private function found(string $state = 'open'): array
    {
        return SecurityFinding::where('state', $state)->orderBy('id')->get()->map(fn (SecurityFinding $finding) => $finding->rule.' '.$finding->path.($finding->line === null ? '' : ':'.$finding->line))->all();
    }

    private function pull(string $source, string $target = 'main'): PullRequest
    {
        return app(PullRequests::class)->open($this->repository, $this->developer, ['title' => 'It', 'source' => $source, 'target' => $target]);
    }

    public function test_a_problem_is_opened_followed_and_fixed(): void
    {
        $this->travelTo('2027-02-01 10:00:00');
        $this->commit('main', 'app/Orders.php', self::RISKY, 'Orders');
        $this->assertSame(['sql-request app/Orders.php:3'], $this->found());
        $this->assertSame(['Owner', 'Maintainer'], Notice::with('user')->orderBy('id')->get()->map(fn (Notice $notice) => $notice->user->name)->all());
        $this->assertSame('- Puts what a request sends into SQL (app/Orders.php:3)', Notice::first()->item['quote']);

        // The line moves: it is the same one
        $this->travel(1)->days();
        $this->commit('main', 'app/Orders.php', str_replace("\n\n", "\n\n// Of the shop\n\n", self::RISKY), 'Comment');
        $finding = SecurityFinding::sole();
        $this->assertSame([5, '2027-02-01'], [$finding->line, $finding->seen_at->toDateString()]);
        $this->assertSame(2, Notice::count());

        $this->commit('main', 'app/Orders.php', "<?php\n\nreturn Order::find(\$id);\n", 'Fix it');
        $this->assertSame([[], ['sql-request app/Orders.php:5']], [$this->found(), $this->found('fixed')]);

        // And it comes back
        $this->commit('main', 'app/Orders.php', self::RISKY, 'Revert');
        $this->assertSame(['sql-request app/Orders.php:3'], $this->found());

        // A branch that is not the default one opens nothing
        $this->commit('other', 'app/More.php', self::RISKY, 'More');
        $this->assertCount(1, $this->found());
    }

    public function test_a_secret_stays_open_until_somebody_revokes_it(): void
    {
        $this->commit('main', 'config/pay.php', "<?php\nreturn ['key' => '".$this->key()."'];\n", 'Pay');
        $this->assertStringNotContainsString($this->key(), json_encode([SecurityFinding::sole()->toArray(), SecurityScan::where('findings', '!=', '[]')->first()->toArray()]));
        $this->commit('main', 'config/pay.php', "<?php\nreturn ['key' => env('PAY')];\n", 'Out of the code');

        $finding = SecurityFinding::sole();
        $this->assertSame('open', $finding->state->value);
        $this->assertNotNull($finding->gone_at);

        $url = $this->address('/security/findings/'.$finding->fingerprint);
        $this->actingAs($this->developer)->put($url, ['reason' => 'revoked'])->assertForbidden();
        $this->actingAs($this->maintainer)->put($url, ['reason' => 'because'])->assertSessionHasErrors('reason');
        $this->put($url, ['reason' => 'revoked', 'note' => 'New one in the secrets'])->assertSessionHasNoErrors();
        $this->assertSame(['dismissed', $this->maintainer->id], [$finding->refresh()->state->value, $finding->decided_by]);
        $this->assertSame('A secret key of Stripe · config/pay.php:2', AuditEvent::where('action', AuditAction::FindingDismissed)->sole()->subject);

        $this->delete($url);
        $this->assertSame('open', $finding->refresh()->state->value);
    }

    public function test_the_dependencies_are_compared_with_the_advisories(): void
    {
        $asked = [];
        $this->upstream['https://packagist.org/api/security-advisories/'] = function ($request) use (&$asked) {
            parse_str($request->body(), $asked);

            return Http::response(['advisories' => ['acme/pdf' => [
                ['advisoryId' => 'PKSA-1', 'title' => 'Runs what is in a picture', 'affectedVersions' => '>=2.0,<2.1.4|>=1.0,<1.9', 'severity' => 'high', 'cve' => 'CVE-2027-1', 'link' => 'https://example.test/1'],
                ['advisoryId' => 'PKSA-2', 'title' => 'Old', 'affectedVersions' => '<1.0', 'severity' => 'critical', 'cve' => null, 'link' => null],
            ]]]);
        };
        $this->upstream['https://registry.npmjs.org/-/npm/v1/security/advisories/bulk'] = Http::response(['lodash' => [['id' => 7, 'url' => 'https://github.com/advisories/GHSA-aaaa-bbbb-cccc', 'title' => 'Pollution', 'severity' => 'moderate', 'vulnerable_versions' => '<4.17.21']]]);
        $this->rules(['reserved' => ['shop/*']]);
        $public = 'https://packagist.org/downloads/';

        $this->commit('main', 'composer.lock', json_encode(['packages' => [
            ['name' => 'acme/pdf', 'version' => 'v2.1.0', 'notification-url' => $public], ['name' => 'shop/core', 'version' => '1.0.0', 'notification-url' => $public],
            ['name' => 'client/secret-project', 'version' => '1.0.0', 'dist' => ['url' => 'https://git.client.test/x.zip']],
        ], 'packages-dev' => []]), 'Lock');
        $this->commit('main', 'web/package-lock.json', json_encode(['packages' => ['node_modules/lodash' => ['version' => '4.17.20', 'resolved' => 'https://registry.npmjs.org/lodash/-/lodash-4.17.20.tgz', 'dev' => true]]]), 'Web');

        // Only the names of the public ones left the server
        $this->assertSame(['acme/pdf'], $asked['packages']);
        $this->assertSame(['CVE-2027-1 composer.lock', 'GHSA-aaaa-bbbb-cccc web/package-lock.json'], $this->found());
        $this->assertSame(['high', 'low'], SecurityFinding::orderBy('id')->pluck('severity')->all());
        $this->assertSame(['2.1.4', '4.17.21'], SecurityFinding::orderBy('id')->get()->pluck('details.fixed')->all());

        // A registry that does not answer fixes nothing
        $this->travel(1)->days();
        $this->upstream['https://packagist.org/api/security-advisories/'] = Http::response('', 503);
        $this->artisan('hub:security-scan')->expectsOutputToContain('1 repository')->assertSuccessful();
        $this->assertCount(2, $this->found());
        $this->assertStringContainsString('The dependencies were not checked', SecurityScan::latest('finished_at')->orderByDesc('id')->first()->remark);

        // The advisories change while the code does not
        $this->upstream['https://packagist.org/api/security-advisories/'] = Http::response(['advisories' => []]);
        $this->artisan('hub:security-scan shop/api')->assertSuccessful();
        $this->assertSame(['CVE-2027-1 composer.lock'], $this->found('fixed'));
        $this->artisan('hub:security-scan shop/none')->assertFailed();
    }

    public function test_a_branch_can_ask_that_a_pull_request_brings_nothing_bad(): void
    {
        app(BranchRules::class)->save($this->repository, null, ['pattern' => 'main', 'push' => 'maintainer', 'merge' => 'developer', 'security' => true], $this->owner);
        $this->commit('main', 'app/Old.php', self::RISKY, 'There already');
        $this->commit('fix', 'app/Fine.php', "<?php\n", 'Fine');
        $this->assertTrue(Readiness::of($this->pull('fix'))->isReady());

        $this->commit('orders', 'app/Orders.php', self::RISKY, 'Orders');
        $pull = $this->pull('orders');
        $this->assertSame(['It brings a problem of security, high or worse.'], Readiness::of($pull)->waiting);
        $this->actingAs($this->maintainer)->get($this->address('/pulls/2'))->assertInertia(fn ($page) => $page
            ->where('merge.security_needed', true)->has('merge.findings', 1)->where('merge.findings.0.path', 'app/Orders.php'));
        $this->get($this->address('/pulls/2/changes'))->assertInertia(fn ($page) => $page->where('notes.0.message', 'Puts what a request sends into SQL')->where('notes.0.line', 3));

        try {
            app(PullRequests::class)->merge($pull, $this->maintainer, ['head_sha' => $pull->head_sha]);
            $this->fail('It was merged.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('It brings a problem of security', $e->getMessage());
        }

        // Somebody who may decides that it is not one, before it is in the default branch
        $fingerprint = collect(SecurityScan::where('commit_sha', $pull->head_sha)->sole()->findings)->firstWhere('path', 'app/Orders.php')['fingerprint'];
        $this->put($this->address('/security/findings/'.$fingerprint), ['reason' => 'false'])->assertSessionHasNoErrors();
        $this->assertTrue(Readiness::of($pull)->isReady());
        app(PullRequests::class)->merge($pull->refresh(), $this->maintainer, ['head_sha' => $pull->head_sha]);
        $this->assertSame(['sql-request app/Orders.php:3'], $this->found('dismissed'));
        $this->assertSame(['sql-request app/Old.php:3'], $this->found());
        $this->put($this->address('/security/findings/nothing'), ['reason' => 'false'])->assertNotFound();
    }

    public function test_the_pages_show_what_a_person_can_read(): void
    {
        $this->commit('main', 'app/Orders.php', self::RISKY, 'Orders');
        $other = Project::factory()->create();
        $stranger = User::factory()->create();
        $other->addMember($stranger, ProjectRole::Owner);

        $this->actingAs($this->reporter)->get('/security')->assertInertia(fn ($page) => $page->component('security/index')->has('findings', 1)->where('severities.high', 1)->where('findings.0.can_decide', false)->where('findings.0.repository', 'shop/api'));
        $this->get('/security?state=fixed')->assertInertia(fn ($page) => $page->has('findings', 0));
        $this->get('/security?kind=secret')->assertInertia(fn ($page) => $page->has('findings', 0)->where('kinds.2.count', 1));
        $this->get($this->address('/security'))->assertInertia(fn ($page) => $page->has('findings', 1)->where('scan.running', false)->where('refuse_secrets', true));
        $this->post($this->address('/security/scan'))->assertForbidden();
        $this->put($this->address('/security'), ['refuse_secrets' => false])->assertForbidden();

        $this->actingAs($stranger)->get('/security')->assertInertia(fn ($page) => $page->has('findings', 0));
        $this->get('/security?project=shop')->assertInertia(fn ($page) => $page->has('findings', 0));
        $this->get($this->address('/security'))->assertNotFound();
    }

    public function test_a_scan_that_breaks_says_so_and_old_ones_are_forgotten(): void
    {
        $scans = app(SecurityScans::class);
        $scan = $scans->run($this->repository, str_repeat('b', 40));
        $this->assertNotNull($scan->error);
        $this->assertNull($scans->open($this->repository, str_repeat('b', 40)));

        $this->commit('main', 'a.txt', 'a', 'A');
        $this->assertSame(2, SecurityScan::count());
        $this->travel(40)->days();
        $this->assertSame(1, $scans->prune());
        $this->assertSame($this->repository->git()->branchCommit('main'), SecurityScan::sole()->commit_sha);
    }
}
