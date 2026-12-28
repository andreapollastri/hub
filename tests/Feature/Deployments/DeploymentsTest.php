<?php

namespace Tests\Feature\Deployments;

use App\Enums\DeploymentKind;
use App\Enums\DeploymentStatus;
use App\Enums\PipelineStatus;
use App\Enums\ProjectRole;
use App\Models\Deployment;
use App\Models\SecurityFinding;
use App\Services\Deployments\Deployer;
use App\Services\Deployments\Deployments;
use App\Services\Deployments\Environments;
use App\Services\Git\BranchRules;
use App\Services\Security\SecurityScans;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\WithServers;
use Tests\TestCase;

class DeploymentsTest extends TestCase
{
    use RefreshDatabase, WithServers;

    private const PRODUCTION = "production:\n  target: cipi://prod-01/shop\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpServers();
    }

    private function deployments(): Deployments
    {
        return app(Deployments::class);
    }

    /** @return list<string> */
    private function steps(?Deployment $deployment = null): array
    {
        return array_map(fn (array $step) => $step['key'].' '.$step['state'], ($deployment ?? $this->last())->steps);
    }

    public function test_a_commit_whose_pipeline_passed_goes_to_its_environment(): void
    {
        $commit = $this->deploySection(self::PRODUCTION);
        $run = $this->pipeline($commit);

        $deployment = $this->last();
        $this->assertSame([DeploymentStatus::Checking, 1, $run->id, $this->developer->id], [$deployment->status, $deployment->number, $deployment->pipeline_run_id, $deployment->user_id]);
        $this->work();

        $deployment->refresh();
        $this->assertSame([DeploymentStatus::Succeeded, null, '1', 'https://shop.example.com'], [$deployment->status, $deployment->error, $deployment->release, $deployment->url]);
        $this->assertSame(['pipeline done', 'scan done', 'prepare done', 'deploy done'], $this->steps());
        $this->assertSame([$commit, 'hub/production'], [$this->cipi->live('shop'), $this->cipi->apps['shop']['branch']]);
        $environment = $this->environment();
        $this->assertSame([$commit, '1', $deployment->id], [$environment->live_commit, $environment->live_release, $environment->live_deployment_id]);
    }

    public function test_what_goes_out_is_the_commit_that_was_checked_and_not_the_last_one(): void
    {
        $commit = $this->deploySection(self::PRODUCTION);
        $this->pipeline($commit);
        $this->commit('main', 'later.php', "<?php\n", 'Not checked yet');
        $this->work();

        $this->assertSame($commit, $this->cipi->live('shop'));
    }

    public function test_a_pipeline_that_passed_counts_also_when_a_later_one_was_canceled(): void
    {
        $commit = $this->deploySection(self::PRODUCTION);
        $this->pipeline($commit);
        $this->pipeline($commit, status: PipelineStatus::Canceled);
        $this->work();
        $this->assertSame([DeploymentStatus::Succeeded, 1], [$this->last()->status, $this->last()->pipeline_run_id]);
    }

    public function test_a_pipeline_that_fails_or_runs_by_the_clock_deploys_nothing(): void
    {
        $commit = $this->deploySection(self::PRODUCTION);
        $this->pipeline($commit, status: PipelineStatus::Failed);
        $this->pipeline($commit, trigger: 'schedule');
        $this->pipeline($this->commit('feature', 'a.php', "<?php\n", 'On a branch'), 'feature');

        $this->assertSame(0, Deployment::count());
    }

    public function test_the_branches_and_tags_an_environment_takes(): void
    {
        $this->deploySection("staging:\n  on: [main, 'release/*']\n  target: cipi://prod-01/shop\nproduction:\n  on: { tags: 'v*' }\n  target: cipi://prod-01/shop\nby-hand:\n  on: manual\n  target: cipi://prod-01/shop\n");
        $names = fn (string $type, string $ref) => $this->repository->environments()->get()->filter->takes($type, $ref)->pluck('name')->all();

        $this->assertSame(['staging'], $names('branch', 'main'));
        $this->assertSame(['staging'], $names('branch', 'release/2.1'));
        $this->assertSame([], $names('branch', 'feature/v1'));
        $this->assertSame(['production'], $names('tag', 'v1.4.0'));
        $this->assertSame([], $names('tag', 'main'));
    }

    public function test_the_file_of_a_branch_opens_no_door(): void
    {
        $this->deploySection(self::PRODUCTION);
        $commit = $this->commit('feature', '.hub.yml', "stages:\n  test:\n    - run: echo ok\ndeploy:\n  production:\n    on: feature\n    target: cipi://prod-01/shop\n", 'Let me in');
        $this->pipeline($commit, 'feature');

        $this->assertSame(0, Deployment::count());
        $this->assertNull($this->environment()->settings['branches']);
    }

    public function test_a_problem_of_security_stops_it_until_somebody_looks(): void
    {
        $this->commit('main', 'app/Orders.php', "<?php\n\nreturn DB::select(\"select * from orders where id = {\$request->id}\");\n", 'Risky');
        $commit = $this->deploySection(self::PRODUCTION);
        $this->pipeline($commit);
        $this->work();

        $this->assertSame([DeploymentStatus::Blocked, 'This commit has a problem of security, high or worse: Puts what a request sends into SQL. Fix it, or dismiss it with a reason, then deploy.'], [$this->last()->status, $this->last()->error]);
        $this->assertSame([], $this->cipi->jobs);

        app(SecurityScans::class)->dismiss($this->repository, SecurityFinding::sole()->fingerprint, ['reason' => 'revoked'], $this->owner);
        $this->deployments()->byHand($this->environment(), ['ref' => 'main'], $this->developer, ProjectRole::Developer);
        $this->work();
        $this->assertSame(DeploymentStatus::Succeeded, $this->last()->status);
    }

    public function test_one_that_asks_first_waits_for_an_approval(): void
    {
        $this->pipeline($this->deploySection(self::PRODUCTION."  approval: required\n"));
        $this->work(3);
        $deployment = $this->last();
        $this->assertSame([DeploymentStatus::Waiting, []], [$deployment->status, $this->cipi->jobs]);

        $this->deployments()->approve($deployment, $this->maintainer);
        $this->work();
        $deployment->refresh();
        $this->assertSame([DeploymentStatus::Succeeded, $this->maintainer->id], [$deployment->status, $deployment->decided_by]);
        $this->assertContains('Maintainer (Hub)', $this->cipi->actors);

        $this->expectException(ValidationException::class);
        $this->deployments()->approve($deployment, $this->owner);
    }

    public function test_a_no_is_a_no_with_its_reason(): void
    {
        $this->pipeline($this->deploySection(self::PRODUCTION."  approval: required\n"));
        $this->work(3);
        $this->deployments()->reject($this->last(), ['note' => 'Not on a Friday'], $this->owner);

        $this->assertSame([DeploymentStatus::Rejected, 'Not on a Friday', []], [$this->last()->status, $this->last()->note, $this->cipi->jobs]);
    }

    public function test_hub_can_ask_first_where_the_file_does_not(): void
    {
        $commit = $this->deploySection(self::PRODUCTION);
        app(Environments::class)->update($this->environment(), ['always_ask' => true], $this->owner);
        $this->pipeline($commit);
        $this->work(3);

        $this->assertSame(DeploymentStatus::Waiting, $this->last()->status);
    }

    public function test_a_newer_commit_takes_the_place_of_one_that_waits_and_an_older_one_does_not(): void
    {
        $first = $this->deploySection(self::PRODUCTION."  approval: required\n");
        $second = $this->commit('main', 'b.php', "<?php\n", 'Second');
        $this->pipeline($first);
        $this->work(3);
        $this->pipeline($second);
        $this->work(3);
        $this->assertSame([DeploymentStatus::Superseded, DeploymentStatus::Waiting], Deployment::orderBy('id')->get()->pluck('status')->all());

        // The pipeline of the first one was run again
        $this->pipeline($first);
        $this->assertSame(2, Deployment::count());
    }

    public function test_the_same_commit_does_not_go_twice_unless_the_first_time_failed(): void
    {
        $commit = $this->deploySection(self::PRODUCTION);
        $this->cipi->fails['deploy'] = true;
        $this->pipeline($commit);
        $this->work();
        $this->assertSame([DeploymentStatus::Failed, 'The deploy failed. The release of before is still there.'], [$this->last()->status, $this->last()->error]);

        $this->cipi->fails = [];
        $this->pipeline($commit);
        $this->work();
        $this->pipeline($commit);
        $this->assertSame([DeploymentStatus::Failed, DeploymentStatus::Succeeded], Deployment::orderBy('id')->get()->pluck('status')->all());
    }

    public function test_only_one_at_a_time_goes_to_an_environment(): void
    {
        $this->pipeline($this->deploySection(self::PRODUCTION));
        $this->cipi->pace = 5;
        $first = $this->last();
        $deployer = app(Deployer::class);
        $deployer->advance($first);
        $this->assertSame(DeploymentStatus::Running, $first->fresh()->status);

        $this->pipeline($this->commit('main', 'b.php', "<?php\n", 'Second'));
        $second = $this->last();
        $deployer->advance($second);
        $this->assertSame(DeploymentStatus::Queued, $second->fresh()->status);

        $this->work();
        $this->assertSame([DeploymentStatus::Succeeded, DeploymentStatus::Succeeded], [$first->fresh()->status, $second->fresh()->status]);
        $this->assertSame($second->commit_sha, $this->cipi->live('shop'));
    }

    public function test_a_paused_environment_keeps_the_last_one_for_later(): void
    {
        $commit = $this->deploySection(self::PRODUCTION);
        app(Environments::class)->update($this->environment(), ['paused' => true, 'why' => 'Black Friday'], $this->maintainer);
        $this->pipeline($commit);
        $this->work(5);
        $this->assertSame(DeploymentStatus::Queued, $this->last()->status);

        app(Environments::class)->update($this->environment(), ['paused' => false], $this->maintainer);
        $this->work();
        $this->assertSame(DeploymentStatus::Succeeded, $this->last()->status);
    }

    public function test_the_secrets_reach_the_env_and_no_page(): void
    {
        $this->project->secrets()->create(['name' => 'STRIPE_LIVE', 'value' => 'sk_test_value_of_stripe']);
        $this->pipeline($this->deploySection(self::PRODUCTION."  env:\n    STRIPE_KEY: \$STRIPE_LIVE\n    LOG_LEVEL: warning\n    APP_DEBUG: false\n"));
        $this->work();

        $this->assertSame(['STRIPE_KEY' => 'sk_test_value_of_stripe', 'LOG_LEVEL' => 'warning', 'APP_DEBUG' => 'false'], $this->cipi->apps['shop']['env']);
        $this->assertStringNotContainsString('sk_test', (string) json_encode($this->last()));
        $this->assertSame("→ deploy with ••••••\nAll good", $this->last()->log['deploy']);
    }

    public function test_a_secret_that_is_not_there_stops_it_before_the_server_knows(): void
    {
        $this->pipeline($this->deploySection(self::PRODUCTION."  env: [STRIPE_KEY]\n"));
        $this->work();

        $this->assertSame([DeploymentStatus::Failed, 'This project has no secret named STRIPE_KEY. A maintainer adds it in the secrets of the project.'], [$this->last()->status, $this->last()->error]);
        $this->assertSame([], $this->cipi->jobs);
    }

    public function test_a_release_that_does_not_answer_is_taken_back(): void
    {
        $good = $this->deploySection(self::PRODUCTION."  health: /up\n");
        $this->pipeline($good);
        $this->work();
        $this->assertSame('https://shop.example.com/up', $this->cipi->apps['shop']['health_url']);
        $this->assertContains('health done', $this->steps());

        $this->cipi->health['shop'] = '500';
        $this->pipeline($this->commit('main', 'b.php', "<?php\n", 'Broken'));
        $this->work();

        $this->assertSame([DeploymentStatus::RolledBack, 'The new release does not work: /up answers HTTP 500.'], [$this->last()->status, $this->last()->error]);
        $this->assertSame(['health failed', 'undo done'], array_slice($this->steps(), -2));
        $this->assertSame([$good, $good], [$this->cipi->live('shop'), $this->environment()->live_commit]);
        // A deploy by hand on the server would not bring it back
        $this->assertSame($good, $this->repository->git()->branchCommit('hub/production'));
    }

    public function test_the_first_release_has_nothing_to_go_back_to(): void
    {
        $this->cipi->health['shop'] = '000';
        $this->pipeline($this->deploySection(self::PRODUCTION."  health: /up\n"));
        $this->work();

        $this->assertSame([DeploymentStatus::Failed, 'The new release does not work: /up answers nothing. There is no release before it to go back to.'], [$this->last()->status, $this->last()->error]);
        $this->assertSame($this->last()->commit_sha, $this->environment()->live_commit);
    }

    public function test_a_smoke_test_that_fails_takes_it_back_unless_the_file_says_no(): void
    {
        $section = self::PRODUCTION."  smoke: php artisan shop:smoke\n";
        $this->pipeline($this->deploySection($section));
        $this->work();
        $this->assertContains('smoke done', $this->steps());

        $this->cipi->fails['artisan'] = true;
        $this->pipeline($this->commit('main', 'b.php', "<?php\n", 'Broken'));
        $this->work();
        $this->assertSame([DeploymentStatus::RolledBack, 'The smoke test failed on the new release.'], [$this->last()->status, $this->last()->error]);

        $this->pipeline($this->deploySection($section."  rollback: manual\n"));
        $this->work();
        $this->assertSame([DeploymentStatus::Failed, 'The smoke test failed on the new release. It is still live: roll back, or deploy a fix.'], [$this->last()->status, $this->last()->error]);
        $this->assertSame($this->last()->commit_sha, $this->environment()->live_commit);
    }

    public function test_a_deploy_that_fails_after_the_switch_is_taken_back_too(): void
    {
        $good = $this->deploySection(self::PRODUCTION);
        $this->pipeline($good);
        $this->work();
        $this->cipi->fails['deploy-late'] = true;
        $this->pipeline($this->commit('main', 'b.php', "<?php\n", 'Half broken'));
        $this->work();

        $this->assertSame([DeploymentStatus::RolledBack, 'The deploy failed after the new release went live.', $good], [$this->last()->status, $this->last()->error, $this->cipi->live('shop')]);
    }

    public function test_going_back_and_forth(): void
    {
        $first = $this->deploySection(self::PRODUCTION);
        $this->pipeline($first);
        $this->work();
        $second = $this->commit('main', 'b.php', "<?php\n", 'Second');
        $this->pipeline($second);
        $this->work();

        $back = $this->deployments()->rollback($this->environment(), $this->maintainer);
        $this->work();
        $back->refresh();
        $this->assertSame([DeploymentKind::Rollback, DeploymentStatus::Succeeded, $first, '1'], [$back->kind, $back->status, $back->commit_sha, $back->release]);
        $this->assertSame([$first, $first], [$this->cipi->live('shop'), $this->environment()->live_commit]);
        $this->assertNull($this->deployments()->previous($this->environment()));

        // The one that was taken back goes out again, by hand, without passing the gates twice
        $this->deployments()->byHand($this->environment(), ['ref' => $second], $this->maintainer, ProjectRole::Maintainer);
        $this->work();
        $this->assertSame(['pipeline skipped', 'prepare done', 'deploy done'], $this->steps());
        $this->assertSame($second, $this->cipi->live('shop'));
    }

    public function test_by_hand_goes_only_what_could_go_by_itself(): void
    {
        $this->pipeline($this->deploySection(self::PRODUCTION));
        $this->work();
        $feature = $this->commit('feature', 'c.php', "<?php\n", 'Not merged');
        $this->pipeline($feature, 'feature');

        foreach (['feature' => 'This commit is not in what goes to production: main.', 'nothing' => 'There is no branch, tag or commit called nothing.'] as $ref => $message) {
            try {
                $this->deployments()->byHand($this->environment(), ['ref' => $ref], $this->owner, ProjectRole::Owner);
                $this->fail($ref.' was taken.');
            } catch (ValidationException $e) {
                $this->assertSame([$message], $e->errors()['ref']);
            }
        }

        // In the branch, and with no pipeline
        $this->commit('main', 'd.php', "<?php\n", 'Nobody looked');
        $this->deployments()->byHand($this->environment(), ['ref' => 'main'], $this->owner, ProjectRole::Owner);
        $this->work();
        $this->assertSame([DeploymentStatus::Blocked, 'Only a commit whose pipeline passed goes out, and this one has none.'], [$this->last()->status, $this->last()->error]);
    }

    public function test_an_application_of_another_repository_is_not_touched(): void
    {
        $this->cipi->apps['shop']['repository'] = 'https://github.com/acme/other.git';
        $this->pipeline($this->deploySection(self::PRODUCTION));
        $this->work();

        $this->assertSame([DeploymentStatus::Failed, 'The application shop on prod-01 does not come from this repository.', []], [$this->last()->status, $this->last()->error, $this->cipi->jobs]);
    }

    public function test_a_server_opens_only_to_its_projects(): void
    {
        $this->server->update(['all_projects' => false]);
        $commit = $this->deploySection(self::PRODUCTION);
        $this->pipeline($commit);
        $this->work();
        $this->assertStringStartsWith('There is no server called prod-01 for this project.', $this->last()->error);
        $this->assertSame([], $this->cipi->asked);

        $this->server->projects()->attach($this->project);
        $this->pipeline($commit);
        $this->work();
        $this->assertSame(DeploymentStatus::Succeeded, $this->last()->status);
    }

    public function test_a_server_that_is_away_is_asked_again_for_a_while(): void
    {
        $this->pipeline($this->deploySection(self::PRODUCTION));
        $this->cipi->pace = 3;
        $this->work(2);
        $this->cipi->refuses = 503;
        $this->work(3);
        $this->assertSame(DeploymentStatus::Running, $this->last()->status);
        $this->travel(2)->minutes();
        $this->cipi->refuses = null;
        $this->work();
        $this->assertSame(DeploymentStatus::Succeeded, $this->last()->status);

        $this->pipeline($this->commit('main', 'b.php', "<?php\n", 'Second'));
        $this->work(2);
        $this->cipi->refuses = 503;
        $this->travel(11)->minutes();
        $this->work(2);
        $this->assertSame([DeploymentStatus::Failed, 'Service Unavailable'], [$this->last()->status, $this->last()->error]);
    }

    public function test_nobody_pushes_to_the_branches_hub_moves(): void
    {
        $this->assertNull(BranchRules::refusal($this->repository, ProjectRole::Owner, 'hub/production'));
        $this->pipeline($this->deploySection(self::PRODUCTION));
        $this->work();

        $this->assertSame('hub/production is protected: Hub keeps it for its deployments.', BranchRules::refusal($this->repository->fresh(), ProjectRole::Owner, 'hub/production'));
        $this->assertStringContainsString("hub/*\t0\t0\t0\t0\tHub keeps it for its deployments.", BranchRules::environment($this->repository, ProjectRole::Owner, $this->owner)['HUB_BRANCH_RULES']);
        $this->assertSame(['main'], $this->repository->branches());
    }

    public function test_an_environment_that_leaves_the_file_keeps_its_history(): void
    {
        $this->pipeline($this->deploySection(self::PRODUCTION."staging:\n  target: cipi://prod-01/shop\n"));
        $this->work();
        $this->deploySection("live:\n  target: cipi://prod-01/shop\n");

        $this->assertSame(['live', 'production', 'staging'], $this->repository->environments()->pluck('name')->sort()->values()->all());
        $this->assertSame(['production', 'staging'], $this->repository->environments()->whereNotNull('gone_at')->pluck('name')->sort()->values()->all());

        // A file nobody can read changes nothing
        $this->commit('main', '.hub.yml', 'stages: [', 'Oops');
        $this->assertNull($this->environment('live')->gone_at);
    }

    public function test_what_was_done_on_the_server_by_hand_is_seen(): void
    {
        $this->pipeline($this->deploySection(self::PRODUCTION));
        $this->work();
        $this->cipi->apps['shop']['branch'] = 'main';
        $other = $this->commit('main', 'b.php', "<?php\n", 'Second');
        $this->cipi->deployByHand('shop');
        app(Environments::class)->refresh($this->environment());

        $this->assertSame([$other, '2', null], [$this->environment()->live_commit, $this->environment()->live_release, $this->environment()->live_deployment_id]);
    }
}
