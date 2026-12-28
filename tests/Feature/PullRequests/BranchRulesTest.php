<?php

namespace Tests\Feature\PullRequests;

use App\Enums\AuditAction;
use App\Enums\ProjectRole;
use App\Models\AuditEvent;
use App\Models\BranchRule;
use App\Models\User;
use App\Services\Git\BranchRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\Process;
use Tests\Concerns\WithBranches;
use Tests\TestCase;

class BranchRulesTest extends TestCase
{
    use RefreshDatabase, WithBranches;

    private string $clone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBranches();
        $this->clone = sys_get_temp_dir().'/hub-clone-'.bin2hex(random_bytes(6));
        $this->git(['clone', '--quiet', $this->repository->storagePath(), $this->clone], null);
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->clone, $this->clone.'.sh']))->run();
        parent::tearDown();
    }

    private function git(array $args, ?string $in): Process
    {
        $process = new Process(['git', '-c', 'user.name=T', '-c', 'user.email=t@example.test', ...$args], $in);
        $process->run();

        return $process;
    }

    /** A push of a real Git, received with the rules of this role. */
    private function push(ProjectRole $role, string ...$args): Process
    {
        $lines = ['#!/bin/sh'];

        foreach (BranchRules::environment($this->repository, $role, $this->developer) as $name => $value) {
            $lines[] = 'export '.$name.'='.escapeshellarg($value);
        }

        file_put_contents($this->clone.'.sh', implode("\n", [...$lines, 'exec git receive-pack "$@"', '']));
        chmod($this->clone.'.sh', 0755);

        return $this->git(['push', '--receive-pack='.$this->clone.'.sh', 'origin', ...$args], $this->clone);
    }

    private function change(string $branch = 'main'): void
    {
        $this->git(['checkout', '--quiet', '-B', $branch], $this->clone);
        file_put_contents($this->clone.'/app.php', bin2hex(random_bytes(4)));
        $this->assertTrue($this->git(['commit', '--quiet', '-am', 'Change'], $this->clone)->isSuccessful());
    }

    private function protect(array $rule = []): BranchRule
    {
        return app(BranchRules::class)->save($this->repository, null, $rule + ['pattern' => 'main', 'push' => 'maintainer', 'merge' => 'developer'], $this->owner);
    }

    public function test_a_push_to_a_protected_branch_is_for_the_roles_of_its_rule(): void
    {
        $this->protect();
        $this->change();

        $refused = $this->push(ProjectRole::Developer, 'main');
        $this->assertFalse($refused->isSuccessful());
        $this->assertStringContainsString('Hub: main is protected: only owners and maintainers push to it. Push to another branch and open a pull request.', $refused->getErrorOutput());

        // The same commits go to a branch of their own
        $this->assertTrue($this->push(ProjectRole::Developer, 'main:refs/heads/fix')->isSuccessful());
        $this->assertTrue($this->push(ProjectRole::Maintainer, 'main')->isSuccessful());
    }

    public function test_nobody_rewrites_or_deletes_a_protected_branch(): void
    {
        $rule = $this->protect();
        $this->change();
        $this->assertTrue($this->push(ProjectRole::Owner, 'main')->isSuccessful());

        $this->git(['reset', '--quiet', '--hard', 'HEAD~1'], $this->clone);
        $this->assertStringContainsString('its history cannot be rewritten', $this->push(ProjectRole::Owner, '--force', 'main')->getErrorOutput());
        $this->git(['--git-dir', $this->repository->storagePath(), 'symbolic-ref', 'HEAD', 'refs/heads/other'], null);
        $this->assertStringContainsString('it cannot be deleted', $this->push(ProjectRole::Owner, ':main')->getErrorOutput());

        $rule->update(['force' => true, 'delete' => true]);
        $this->assertTrue($this->push(ProjectRole::Owner, '--force', 'main')->isSuccessful());
        $this->assertTrue($this->push(ProjectRole::Owner, ':main')->isSuccessful());
    }

    public function test_a_pattern_covers_many_branches_and_the_strictest_rule_wins(): void
    {
        $this->protect(['pattern' => 'release/*', 'push' => 'developer']);
        $this->protect(['pattern' => 'release/1.*', 'push' => 'nobody']);
        $this->change('work');

        $this->assertTrue($this->push(ProjectRole::Maintainer, 'work:refs/heads/release/1.0')->isSuccessful(), 'A branch that nobody pushes to is still started by a maintainer');
        $this->change('work');
        $this->assertStringContainsString('nobody pushes to it', $this->push(ProjectRole::Owner, 'work:refs/heads/release/1.0')->getErrorOutput());
        $this->assertStringContainsString('only owners and maintainers create it', $this->push(ProjectRole::Developer, 'work:refs/heads/release/1.1')->getErrorOutput());
        $this->assertTrue($this->push(ProjectRole::Developer, 'work:refs/heads/release/2.0')->isSuccessful());
        $this->assertTrue($this->push(ProjectRole::Developer, 'work:refs/heads/my-release/1.0')->isSuccessful());
        $this->assertTrue($this->push(ProjectRole::Developer, 'work:refs/tags/release/1.0')->isSuccessful(), 'A tag is not a branch');
    }

    public function test_one_branch_refused_does_not_stop_the_others_of_the_same_push(): void
    {
        $this->protect();
        $this->change();

        $this->assertFalse($this->push(ProjectRole::Developer, 'main', 'main:refs/heads/mine')->isSuccessful());
        $this->assertSame(['main', 'mine'], $this->repository->git()->branches());
        $this->assertNotSame($this->repository->git()->branchCommit('main'), $this->repository->git()->branchCommit('mine'));
    }

    public function test_what_hub_keeps_for_itself_is_neither_seen_nor_touched(): void
    {
        $this->repository->git()->keepRef('pulls/1/head', $this->repository->git()->branchCommit('main'));
        $this->change();

        $this->assertStringContainsString('hidden ref', $this->push(ProjectRole::Owner, 'main:refs/hub/pulls/1/head')->getErrorOutput());
        $this->assertStringNotContainsString('refs/hub', $this->push(ProjectRole::Owner, '--dry-run', '--porcelain', '--mirror')->getOutput());
    }

    public function test_the_web_editor_keeps_to_the_rules(): void
    {
        $this->protect();
        $git = $this->repository->git();
        $form = ['content' => 'changed', 'message' => 'Change', 'target' => 'current', 'base' => $git->branchCommit('main')];

        $this->actingAs($this->developer)->get($this->address('/edit/main/app.php'))->assertInertia(fn ($page) => $page->where('protected', 'main is protected: only owners and maintainers push to it.'));
        $this->put($this->address('/edit/main/app.php'), $form)->assertSessionHasErrors('content');
        $this->put($this->address('/edit/main/app.php'), ['target' => 'new', 'branch' => 'edit-1', 'propose' => true] + $form)
            ->assertRedirect(url($this->address('/pulls/new?source=edit-1&target=main')));
        $this->actingAs($this->maintainer)->put($this->address('/edit/main/app.php'), $form)->assertSessionHasNoErrors();
    }

    public function test_owners_write_the_rules_and_the_log_says_so(): void
    {
        $settings = $this->address('/settings/branches');
        $rule = ['pattern' => 'main', 'push' => 'nobody', 'merge' => 'maintainer', 'approvals' => 1, 'pipeline' => true];
        $confirmed = ['auth.password_confirmed_at' => time()];

        $this->actingAs($this->maintainer)->withSession($confirmed)->post($settings, $rule)->assertForbidden();
        $this->actingAs($this->owner)->withSession($confirmed)->post($settings, $rule)->assertSessionHasNoErrors();
        $this->post($settings, $rule)->assertSessionHasErrors('pattern');
        $this->post($settings, ['pattern' => 'a b[c'] + $rule)->assertSessionHasErrors('pattern');

        $saved = $this->repository->branchRules()->sole();
        $this->assertSame([1, true, false], [$saved->approvals, $saved->pipeline, $saved->force]);
        $this->put($settings.'/'.$saved->id, ['approvals' => 2] + $rule)->assertSessionHasNoErrors();
        $this->get($this->address('/settings'))->assertInertia(fn ($page) => $page->where('rules.0.approvals', 2));
        $this->delete($settings.'/'.$saved->id)->assertSessionHasNoErrors();

        $this->assertSame([AuditAction::BranchProtected, AuditAction::BranchRuleChanged, AuditAction::BranchUnprotected],
            AuditEvent::where('action', 'like', 'branch.%')->orderBy('id')->pluck('action')->all());
        // An administrator who is no member writes them too, as the rest of the settings
        $this->actingAs(User::factory()->create()->forceFill(['is_admin' => true]))->withSession($confirmed)->post($settings, $rule)->assertSessionHasNoErrors();
    }

    public function test_a_push_to_a_branch_of_the_deployments_is_refused_for_everybody(): void
    {
        $this->assertTrue($this->push(ProjectRole::Developer, 'HEAD:refs/heads/hub/mine')->isSuccessful());
        $this->repository->environments()->make(['name' => 'production'])->forceFill(['settings' => ['server' => 'prod-01', 'app' => 'shop']])->save();
        $this->repository->unsetRelations();

        $push = $this->push(ProjectRole::Owner, 'HEAD:refs/heads/hub/production');
        $this->assertFalse($push->isSuccessful());
        $this->assertStringContainsString('Hub keeps it for its deployments.', $push->getErrorOutput());
        $this->assertFalse($this->push(ProjectRole::Owner, '--delete', 'hub/mine')->isSuccessful());
    }
}
