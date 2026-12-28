<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\WithApi;
use Tests\Concerns\WithBranches;
use Tests\TestCase;

class CodeAndPullRequestsTest extends TestCase
{
    use RefreshDatabase, WithApi, WithBranches;

    private const R = 'repositories/shop/api';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBranches();
    }

    public function test_directories_and_files_are_read(): void
    {
        $this->commit('main', 'src/Order.php', "<?php\n", 'An order');
        $this->api($this->reporter, 'GET', self::R.'/contents')->assertOk()->assertJsonPath('data.type', 'tree')->assertJsonPath('data.entries.0.path', 'src')->assertJsonPath('data.entries.1.name', 'app.php');
        $this->api($this->reporter, 'GET', self::R.'/contents/src/Order.php')->assertJsonPath('data.type', 'blob')->assertJsonPath('data.content', "<?php\n");
        $this->api($this->reporter, 'GET', self::R.'/contents/nope.php')->assertNotFound();
        $this->api($this->reporter, 'GET', self::R.'/contents/../../secret')->assertNotFound();
        $this->api($this->reporter, 'GET', self::R.'/contents?ref=nope')->assertNotFound();
        $this->api(User::factory()->create(), 'GET', self::R.'/contents')->assertNotFound();
    }

    public function test_a_file_is_written_on_a_branch(): void
    {
        $this->api($this->reporter, 'PUT', self::R.'/contents/a.txt', ['content' => 'a', 'message' => 'A'])->assertForbidden();
        $first = $this->api($this->developer, 'PUT', self::R.'/contents/docs/a.txt', ['content' => "one\n", 'message' => 'Write it'])->assertCreated()->assertJsonPath('data.branch', 'main')->json('data.commit');
        $this->assertSame($first, $this->repository->git()->branchCommit('main'));
        $second = $this->api($this->developer, 'PUT', self::R.'/contents/docs/a.txt', ['content' => base64_encode("two\n"), 'encoding' => 'base64', 'message' => 'Change it'])->assertOk()->json('data.commit');
        $this->assertSame("two\n", $this->repository->git()->blob($second, 'docs/a.txt')['content']);

        // Read before somebody pushed: it is said, and nothing is lost
        $this->api($this->developer, 'PUT', self::R.'/contents/docs/a.txt', ['content' => 'three', 'message' => 'Late', 'base' => $first])->assertUnprocessable();
        $this->api($this->developer, 'PUT', self::R.'/contents/docs/a.txt', ['content' => 'on a branch', 'message' => 'New', 'branch' => 'notes'])->assertOk()->assertJsonPath('data.branch', 'notes');
        $this->assertSame($second, $this->repository->git()->branchCommit('main'));
        $this->api($this->developer, 'PUT', self::R.'/contents/docs/a.txt', ['content' => 'x', 'message' => 'New', 'branch' => 'other', 'from' => 'nope'])->assertJsonValidationErrors('from');
        $this->api($this->developer, 'PUT', self::R.'/contents/docs', ['content' => 'x', 'message' => 'Over it'])->assertJsonValidationErrors('path');
        $this->api($this->developer, 'PUT', self::R.'/contents/b.bin', ['content' => '%%%', 'encoding' => 'base64', 'message' => 'Bad'])->assertJsonValidationErrors('content');
    }

    public function test_the_first_file_of_an_empty_repository(): void
    {
        $this->api($this->maintainer, 'POST', 'projects/shop/repositories', ['name' => 'Empty'])->assertCreated();
        $this->api($this->developer, 'GET', 'repositories/shop/empty/contents')->assertNotFound();
        $this->api($this->developer, 'PUT', 'repositories/shop/empty/contents/README.md', ['content' => "# Hello\n", 'message' => 'First'])->assertCreated()->assertJsonPath('data.branch', 'main');
        $this->api($this->developer, 'GET', 'repositories/shop/empty/contents/README.md')->assertJsonPath('data.content', "# Hello\n");
    }

    public function test_the_rules_of_a_branch_count_here_too(): void
    {
        $this->api($this->owner, 'POST', self::R.'/branch-rules', ['pattern' => 'main'])->assertForbidden();
        $id = $this->fullApi($this->owner, 'POST', self::R.'/branch-rules', ['pattern' => 'main', 'push' => 'nobody', 'merge' => 'maintainer', 'force' => false, 'delete' => false, 'approvals' => 0, 'pipeline' => false, 'security' => false])->assertCreated()->json('data.id');
        $this->api($this->owner, 'PUT', self::R.'/contents/a.txt', ['content' => 'a', 'message' => 'A'])->assertUnprocessable();
        $this->api($this->developer, 'GET', self::R.'/branch-rules')->assertForbidden();
        $this->api($this->maintainer, 'GET', self::R.'/branch-rules')->assertJsonPath('data.0.push', 'nobody');
        $this->fullApi($this->owner, 'PUT', self::R.'/branch-rules/'.$id, ['push' => 'developer', 'merge' => 'developer', 'approvals' => 2])->assertOk()->assertJsonPath('data.push', 'developer');
        $this->fullApi($this->owner, 'PUT', self::R.'/branch-rules/'.$id, ['pipeline' => true])->assertJsonPath('data.approvals', 2)->assertJsonPath('data.pattern', 'main');
        $this->fullApi($this->owner, 'DELETE', self::R.'/branch-rules/'.$id)->assertNoContent();
    }

    public function test_a_secret_is_refused_until_the_person_says_it_is_fine(): void
    {
        $file = ['content' => "<?php\n\n\$key = 'sk_".'live_'."aZ3kP9xQ7mN2vB8cR5tY1wL6';\n", 'message' => 'Pay'];
        $this->api($this->developer, 'PUT', self::R.'/contents/pay.php', $file)->assertJsonValidationErrors('secrets');
        $this->api($this->developer, 'PUT', self::R.'/contents/pay.php', $file + ['allow_secrets' => true])->assertCreated();
    }

    public function test_commits_and_branches_are_compared(): void
    {
        $commit = $this->commit('feature', 'app.php', "<?php\n\none();\n2();\nthree();\n", 'Write two as a number');

        $this->api($this->reporter, 'GET', self::R.'/commits/'.substr($commit, 0, 10))->assertOk()->assertJsonPath('data.sha', $commit)->assertJsonPath('data.files.0.path', 'app.php')->assertJsonPath('data.additions', 1)->assertJsonPath('data.complete', true);
        $this->api($this->reporter, 'GET', self::R.'/commits/0123456789')->assertNotFound();
        $patch = $this->api($this->reporter, 'GET', self::R.'/compare?source=feature')->assertOk()->assertJsonCount(1, 'data.commits')->assertJsonPath('data.head', $commit)->json('data.patch');
        $this->assertStringContainsString("-two();\n+2();\n", $patch);
        $this->api($this->reporter, 'GET', self::R.'/compare')->assertJsonValidationErrors('source');
        $this->assertStringStartsWith("PK\x03\x04", $this->api($this->reporter, 'GET', self::R.'/archive?ref=feature')->assertOk()->streamedContent());
    }

    public function test_a_pull_request_from_the_proposal_to_the_merge(): void
    {
        $this->commit('feature', 'app.php', "<?php\n\none();\n2();\nthree();\n", 'Write two as a number');
        $input = ['title' => 'Numbers', 'description' => 'Because **numbers**', 'source' => 'feature', 'target' => 'main', 'draft' => true, 'reviewers' => [$this->maintainer->id]];
        $this->api($this->reporter, 'POST', self::R.'/pulls', $input)->assertForbidden();
        $this->api($this->developer, 'POST', self::R.'/pulls', ['source' => 'nope'] + $input)->assertJsonValidationErrors('source');
        $answer = $this->api($this->developer, 'POST', self::R.'/pulls', $input)->assertCreated()->assertJsonPath('data.number', 1)->assertJsonPath('data.merge.ready', false)->assertJsonPath('data.reviewers.0.name', 'Maintainer');
        $this->assertSame('Because **numbers**', $answer->json('data.description'));
        $this->assertArrayNotHasKey('description_html', $answer->json('data'));
        $pull = self::R.'/pulls/1';

        $this->api($this->developer, 'PUT', $pull, ['draft' => false, 'title' => 'Numbers, not words'])->assertOk()->assertJsonPath('data.merge.ready', true)->assertJsonPath('data.title', 'Numbers, not words');
        $this->api($this->reporter, 'GET', self::R.'/pulls?source=feature')->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'open');
        $this->api($this->reporter, 'GET', self::R.'/pulls?status=merged')->assertJsonCount(0, 'data');
        $this->api($this->reporter, 'GET', $pull.'/commits')->assertJsonPath('data.0.subject', 'Write two as a number');
        $this->api($this->reporter, 'GET', $pull.'/changes')->assertJsonPath('data.files.0.path', 'app.php')->assertJsonPath('data.deletions', 1);

        $comment = $this->api($this->reporter, 'POST', $pull.'/comments', ['body' => 'Why?', 'path' => 'app.php', 'side' => 'new', 'line' => 4])->assertCreated()->assertJsonPath('data.path', 'app.php')->json('data.id');
        $this->api($this->developer, 'POST', $pull.'/comments', ['body' => 'Shorter', 'thread_id' => $comment])->assertCreated()->assertJsonPath('data.id', $comment);
        $this->api($this->developer, 'PUT', $pull.'/comments/'.$comment, ['body' => 'Mine now'])->assertForbidden();
        $this->api($this->reporter, 'PUT', $pull.'/comments/'.$comment, ['body' => 'Why, please?'])->assertOk()->assertSee('Why, please?');
        $this->api($this->developer, 'PUT', $pull.'/comments/'.$comment.'/resolved', ['resolved' => true])->assertOk();
        $this->assertNotNull($this->repository->pullRequests()->sole()->comments()->find($comment)->resolved_at);
        $this->api($this->reporter, 'GET', $pull.'/comments')->assertJsonCount(1, 'data');

        $this->api($this->reporter, 'POST', $pull.'/reviews', ['verdict' => 'approved'])->assertForbidden();
        $this->api($this->maintainer, 'POST', $pull.'/reviews', ['verdict' => 'approved', 'head_sha' => str_repeat('0', 40)])->assertUnprocessable();
        $this->api($this->maintainer, 'POST', $pull.'/reviews', ['verdict' => 'approved'])->assertCreated()->assertJsonPath('data.merge.approvals', 1);
        $this->api($this->maintainer, 'POST', $pull.'/merge', ['method' => 'merge', 'delete_branch' => true])->assertOk()->assertJsonPath('data.status', 'merged')->assertJsonPath('data.finished_by', 'Maintainer');
        $this->assertNull($this->repository->git()->branchCommit('feature'));
        $kinds = $this->api($this->reporter, 'GET', $pull.'/timeline')->assertOk()->json('data');
        $this->assertGreaterThan(3, count($kinds));
        $this->assertIsString($kinds[0]['at']);
    }

    public function test_a_pull_request_is_closed_and_opened_again(): void
    {
        $this->commit('feature', 'b.php', "<?php\n", 'More');
        $this->api($this->developer, 'POST', self::R.'/pulls', ['title' => 'More', 'source' => 'feature', 'target' => 'main'])->assertCreated();
        $this->api($this->developer, 'PUT', self::R.'/pulls/1/state', ['open' => false])->assertJsonPath('data.status', 'closed');
        $this->api($this->developer, 'PUT', self::R.'/pulls/1/state', [])->assertJsonValidationErrors('open');
        $this->api($this->developer, 'PUT', self::R.'/pulls/1/state', ['open' => true])->assertJsonPath('data.status', 'open');
        $this->api($this->developer, 'PUT', self::R.'/pulls/1/reviewers', ['reviewers' => [$this->owner->id]])->assertJsonPath('data.reviewers.0.name', 'Owner');
        $this->api($this->developer, 'PUT', self::R.'/pulls/1/state', ['open' => false])->assertOk();
        $this->api($this->developer, 'DELETE', self::R.'/pulls/1/branch')->assertNoContent();
        $this->assertNull($this->repository->git()->branchCommit('feature'));
    }
}
