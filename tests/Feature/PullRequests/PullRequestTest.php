<?php

namespace Tests\Feature\PullRequests;

use App\Enums\PipelineStatus;
use App\Enums\PullRequestStatus;
use App\Models\PipelineRun;
use App\Models\PullRequest;
use App\Models\User;
use App\Services\Git\Diff;
use App\Services\Git\PushRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\WithBranches;
use Tests\TestCase;

class PullRequestTest extends TestCase
{
    use RefreshDatabase, WithBranches;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBranches();
    }

    private function open(array $input = []): PullRequest
    {
        $this->repository->git()->branchCommit('feature') ?? $this->commit('feature', 'app.php', "<?php\n\none();\n2();\nthree();\n", 'Write two as a number');
        $this->actingAs($this->developer)->post($this->address('/pulls'), $input + ['title' => 'Numbers', 'source' => 'feature', 'target' => 'main'])->assertSessionHasNoErrors();

        return $this->repository->pullRequests()->latest('id')->firstOrFail();
    }

    private function url(PullRequest $pull, string $path = ''): string
    {
        return $this->address('/pulls/'.$pull->number.$path);
    }

    private function rule(array $rule): void
    {
        $this->repository->branchRules()->create($rule + ['pattern' => 'main']);
    }

    public function test_two_branches_are_compared_and_proposed(): void
    {
        $this->commit('feature', 'app.php', "<?php\n\none();\n2();\nthree();\n", 'Write two as a number');

        $this->actingAs($this->developer)->get($this->address('/pulls/new?source=feature'))->assertInertia(fn ($page) => $page
            ->component('pulls/create')->where('target', 'main')->where('compared.title', 'Write two as a number')->count('compared.commits', 1)
            ->where('compared.diff.files.0.path', 'app.php')->where('compared.diff.additions', 1)->where('compared.diff.deletions', 1));

        $pull = $this->open(['description' => 'Because **numbers** <script>', 'reviewers' => [$this->maintainer->id, $this->developer->id]]);
        $this->assertSame(1, $pull->number);
        $this->assertSame(['Maintainer'], $pull->reviewers->pluck('name')->all(), 'Nobody reviews their own');

        $this->get($this->url($pull))->assertInertia(fn ($page) => $page
            ->component('pulls/show')->where('pull.commits', 1)->where('pull.files_count', 1)->where('merge.ready', true)->where('open_pulls', 1)
            ->where('pull.description_html', '<p>Because <strong>numbers</strong> &lt;script&gt;</p>'));
        $this->post($this->address('/pulls'), ['title' => 'Again', 'source' => 'feature', 'target' => 'main'])->assertSessionHasErrors('source');
        $this->post($this->address('/pulls'), ['title' => 'Same', 'source' => 'main', 'target' => 'main'])->assertSessionHasErrors('source');
        $this->get($this->address('/pulls'))->assertInertia(fn ($page) => $page->count('pulls', 1)->where('counts.open', 1));
    }

    public function test_a_reader_reads_and_comments_and_a_stranger_finds_nothing(): void
    {
        $pull = $this->open();

        $this->actingAs($this->reporter)->get($this->url($pull))->assertOk();
        $this->post($this->url($pull, '/comments'), ['body' => 'Nice'])->assertSessionHasNoErrors();
        $this->post($this->url($pull, '/reviews'), ['verdict' => 'approved'])->assertForbidden();
        $this->post($this->url($pull, '/merge'))->assertSessionHasErrors('merge');
        $this->post($this->address('/pulls'), [])->assertForbidden();

        $this->actingAs(User::factory()->create())->get($this->url($pull))->assertNotFound();
    }

    public function test_merging_puts_the_branch_into_the_target(): void
    {
        $pull = $this->open();
        $this->commit('main', 'README.md', '# Shop', 'Add a readme', $this->maintainer);

        $this->actingAs($this->maintainer)->post($this->url($pull, '/merge'), ['delete_branch' => true])->assertSessionHasNoErrors();

        $git = $this->repository->git();
        $pull->refresh();
        $this->assertSame(PullRequestStatus::Merged, $pull->status);
        $this->assertSame($git->branchCommit('main'), $pull->merge_sha);
        $this->assertSame("Merge pull request #1 from feature\n\nNumbers", $git->message($pull->merge_sha));
        $this->assertStringContainsString('2();', $git->blob($pull->merge_sha, 'app.php')['content']);
        $this->assertSame('# Shop', $git->blob($pull->merge_sha, 'README.md')['content']);
        $this->assertSame(['main'], $git->branches());
        $this->assertSame(['opened', 'merged', 'branch_removed'], $pull->events()->pluck('type')->all());

        // What it changed can be read for good
        $this->get($this->url($pull, '/changes'))->assertInertia(fn ($page) => $page->where('diff.files_count', 1)->where('pull.commits', 1));
        $this->post($this->url($pull, '/merge'))->assertSessionHasErrors('pull_request');
    }

    public function test_squashing_makes_one_commit_of_the_author(): void
    {
        $pull = $this->open();
        $this->commit('feature', 'other.php', '<?php', 'And another', $this->maintainer);
        $main = $this->repository->git()->branchCommit('main');

        $this->actingAs($this->maintainer)->post($this->url($pull, '/merge'), ['method' => 'squash'])->assertSessionHasNoErrors();

        $git = $this->repository->git();
        $commit = $git->lastCommit($git->branchCommit('main'));
        $this->assertSame('Developer', $commit['author_name']);
        $this->assertSame("Numbers (#1)\n\nCo-authored-by: Maintainer <{$this->maintainer->email}>", $git->message($commit['sha']));
        $this->assertSame($main, $git->parentOf($commit['sha']));
        $this->get($this->url($pull))->assertInertia(fn ($page) => $page->where('pull.status', 'merged')->where('pull.commits', 2)->where('merge.can_delete_branch', true));
        $this->delete($this->url($pull, '/branch'))->assertSessionHasNoErrors();
        $this->assertSame(['main'], $git->branches());
    }

    public function test_conflicts_are_named_and_stop_the_merge(): void
    {
        $pull = $this->open();
        $this->commit('main', 'app.php', "<?php\n\none();\nzwei();\nthree();\n", 'In German', $this->maintainer);

        $this->actingAs($this->maintainer)->get($this->url($pull))->assertInertia(fn ($page) => $page->where('merge.conflicts', ['app.php'])->where('merge.ready', false));
        $this->post($this->url($pull, '/merge'))->assertSessionHasErrors(['merge' => 'It has conflicts with main.']);
    }

    public function test_the_rules_of_the_target_ask_for_approvals_that_saw_the_last_commit(): void
    {
        $this->rule(['approvals' => 1, 'merge' => 'maintainer']);
        $pull = $this->open();

        $this->post($this->url($pull, '/reviews'), ['verdict' => 'approved'])->assertSessionHasErrors(['verdict' => 'This pull request is yours: somebody else has to review it.']);
        $this->actingAs($this->maintainer)->post($this->url($pull, '/merge'))->assertSessionHasErrors(['merge' => 'It needs an approval.']);
        $this->post($this->url($pull, '/reviews'), ['verdict' => 'approved'])->assertSessionHasNoErrors();

        $this->commit('feature', 'other.php', '<?php evil();', 'One more thing');
        $this->post($this->url($pull, '/merge'))->assertSessionHasErrors(['merge' => 'It needs an approval.']);
        $this->post($this->url($pull, '/reviews'), ['verdict' => 'approved', 'head_sha' => $pull->head_sha])->assertSessionHasErrors('verdict');

        $this->post($this->url($pull, '/reviews'), ['verdict' => 'changes', 'body' => 'No.'])->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->post($this->url($pull, '/reviews'), ['verdict' => 'approved'])->assertSessionHasNoErrors();
        $this->post($this->url($pull, '/merge'))->assertSessionHasErrors(['merge' => 'Maintainer asked for changes.']);
        $this->actingAs($this->maintainer)->post($this->url($pull, '/reviews'), ['verdict' => 'approved'])->assertSessionHasNoErrors();

        $this->actingAs($this->developer)->post($this->url($pull, '/merge'))->assertSessionHasErrors(['merge' => 'Only owners and maintainers merge into it.']);
        $this->actingAs($this->maintainer)->post($this->url($pull, '/merge'))->assertSessionHasNoErrors();
    }

    public function test_the_rules_of_the_target_ask_for_a_pipeline_that_passed(): void
    {
        $this->rule(['pipeline' => true]);
        $pull = $this->open();
        $run = fn (PipelineStatus $status) => PipelineRun::start($this->repository, null, ['trigger' => 'push', 'ref' => 'feature', 'ref_type' => 'branch', 'commit_sha' => $pull->head_sha, 'commit_subject' => 'x', 'status' => $status]);

        $this->post($this->url($pull, '/merge'))->assertSessionHasErrors(['merge' => 'Its last commit has no pipeline, and main asks for one that passed.']);
        $run(PipelineStatus::Failed);
        $this->post($this->url($pull, '/merge'))->assertSessionHasErrors(['merge' => 'The pipeline of its last commit did not pass.']);
        $run(PipelineStatus::Passed);
        $this->get($this->url($pull))->assertInertia(fn ($page) => $page->where('pipeline.status', 'passed')->where('merge.ready', true));
        $this->post($this->url($pull, '/merge'))->assertSessionHasNoErrors();
    }

    public function test_a_draft_waits(): void
    {
        $pull = $this->open(['draft' => true]);

        $this->post($this->url($pull, '/merge'))->assertSessionHasErrors(['merge' => 'It is a draft.']);
        $this->put($this->url($pull), ['draft' => false, 'title' => 'Better numbers'])->assertSessionHasNoErrors();
        $this->post($this->url($pull, '/merge'))->assertSessionHasNoErrors();
        $this->assertSame(['opened', 'renamed', 'ready', 'merged'], $pull->events()->pluck('type')->all());
    }

    public function test_a_comment_follows_its_line_until_the_line_changes(): void
    {
        $pull = $this->open();
        $this->actingAs($this->maintainer);
        $this->post($this->url($pull, '/comments'), ['body' => 'Why?', 'path' => 'app.php', 'side' => 'new', 'line' => 4])->assertSessionHasNoErrors();
        $this->post($this->url($pull, '/comments'), ['body' => 'Nowhere', 'path' => 'app.php', 'side' => 'new', 'line' => 40])->assertSessionHasErrors('line');
        $thread = $pull->comments()->sole();
        $this->assertSame('2();', $thread->excerpt[3][3]);

        $line = fn () => $this->get($this->url($pull, '/changes'))->inertiaProps('threads.0.line');
        $this->assertSame(4, $line());
        $this->commit('feature', 'app.php', "<?php\n\n// New\n// lines\none();\n2();\nthree();\n", 'Explain');
        $this->assertSame(6, $line());
        $this->commit('feature', 'app.php', "<?php\n\none();\nII();\nthree();\n", 'In Latin');
        $this->assertNull($line());

        $this->actingAs($this->developer)->post($this->url($pull, '/comments'), ['body' => 'Now?', 'thread_id' => $thread->id])->assertSessionHasNoErrors();
        $this->put($this->url($pull, '/comments/'.$thread->id.'/resolved'), ['resolved' => true])->assertSessionHasNoErrors();
        $shown = collect($this->get($this->url($pull))->inertiaProps('timeline'))->firstWhere('kind', 'thread')['thread'];
        $this->assertSame(['Developer', 2], [$shown['resolved_by'], count($shown['comments'])]);
        $this->put($this->url($pull, '/comments/'.$thread->id), ['body' => 'Mine now'])->assertForbidden();
        $this->delete($this->url($pull, '/comments/'.$thread->id))->assertForbidden();
        $this->actingAs($this->maintainer)->delete($this->url($pull, '/comments/'.$thread->id))->assertSessionHasNoErrors();
        $this->assertSame(0, $pull->comments()->count());
    }

    public function test_pushes_move_it_along_and_end_it(): void
    {
        $pull = $this->open();
        $this->commit('feature', 'other.php', '<?php', 'More');
        $this->assertSame($this->repository->git()->branchCommit('feature'), $pull->refresh()->head_sha);

        // Somebody merged it on their computer and pushed
        $git = $this->repository->git();
        $before = $git->refs();
        $git->moveRef('refs/heads/main', $git->branchCommit('feature'), $git->branchCommit('main'));
        app(PushRecorder::class)->record($this->repository, $this->maintainer, $before);
        $this->assertSame(PullRequestStatus::Merged, $pull->refresh()->status);
        $this->assertSame(['opened', 'pushed', 'merged'], $pull->events()->pluck('type')->all());
    }

    public function test_it_closes_with_its_branch_and_opens_again_with_it(): void
    {
        $pull = $this->open();
        $git = $this->repository->git();
        $head = $git->branchCommit('feature');
        $before = $git->refs();
        $git->deleteBranch('feature', $head);
        app(PushRecorder::class)->record($this->repository, $this->developer, $before);

        $this->assertSame(PullRequestStatus::Closed, $pull->refresh()->status);
        $this->put($this->url($pull, '/state'), ['open' => true])->assertSessionHasErrors('pull_request');
        $git->moveRef('refs/heads/feature', $head, null);
        $this->put($this->url($pull, '/state'), ['open' => true])->assertSessionHasNoErrors();
        $this->put($this->url($pull, '/state'), ['open' => false])->assertSessionHasNoErrors();
        $this->assertSame(['opened', 'branch_deleted', 'reopened', 'closed'], $pull->events()->pluck('type')->all());
    }

    public function test_the_diff_reads_names_and_changes_of_every_kind(): void
    {
        $git = $this->repository->git();
        $this->commit('kinds', 'con spazi è "virgolette".txt', "uno\n", 'Odd name');
        $this->commit('kinds', 'image.png', "\x89PNG\0\0", 'Binary');
        $this->commit('kinds', 'long.txt', implode("\n", range(1, 900)), 'Long');
        $diff = Diff::between($git, $git->branchCommit('main'), $git->branchCommit('kinds'));
        $files = collect($diff['files'])->keyBy('path');

        $this->assertSame([['+', null, 1, 'uno']], $files['con spazi è "virgolette".txt']['hunks'][0]['lines']);
        $this->assertSame(['added', true], [$files['image.png']['status'], $files['image.png']['binary']]);
        $this->assertSame([true, []], [$files['long.txt']['large'], $files['long.txt']['hunks']]);
        $this->assertCount(900, Diff::between($git, $git->branchCommit('main'), $git->branchCommit('kinds'), 'long.txt')['files'][0]['hunks'][0]['lines']);
    }

    public function test_the_history_and_a_commit_have_pages(): void
    {
        $commit = $this->commit('feature', 'app.php', "<?php\n", 'Empty it');

        $this->actingAs($this->reporter)->get($this->address('/commits/feature'))->assertInertia(fn ($page) => $page->component('repositories/commits')->count('commits', 2)->where('more', false));
        $this->get($this->address('/commit/'.$commit))->assertInertia(fn ($page) => $page->component('repositories/commit')->where('message', 'Empty it')->where('diff.deletions', 4));
        $this->get($this->address('/commit/'.$this->repository->git()->parentOf($commit)))->assertInertia(fn ($page) => $page->where('diff.files.0.status', 'added'));
        $this->get($this->address('/commit/deadbeef'))->assertNotFound();
    }
}
