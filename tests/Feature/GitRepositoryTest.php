<?php

namespace Tests\Feature;

use App\Services\Git\GitException;
use App\Services\Git\GitRepository;
use Tests\TestCase;

class GitRepositoryTest extends TestCase
{
    private GitRepository $git;

    protected function setUp(): void
    {
        parent::setUp();

        $this->git = GitRepository::init(config('hub.repositories_path').'/aa/test.git');
    }

    private function commit(string $path, string $content, ?string $parent = null, string $branch = 'main', bool $newBranch = false): string
    {
        return $this->git->commitFile($branch, $parent, $path, $content, 'Change '.$path, 'Ada', 'ada@example.test', $newBranch);
    }

    public function test_a_new_repository_is_empty(): void
    {
        $this->assertTrue($this->git->exists());
        $this->assertTrue($this->git->isEmpty());
        $this->assertSame('main', $this->git->headBranch());
        $this->assertNull($this->git->resolveCommit('main'));
    }

    public function test_commits_build_a_browsable_tree(): void
    {
        $first = $this->commit('README.md', "# Test\n");
        $second = $this->commit('app/Models/Order.php', "<?php\n", $first);
        $third = $this->commit('artisan', "#!/usr/bin/env php\n", $second);

        $this->assertSame(['main'], $this->git->branches());
        $this->assertSame($third, $this->git->resolveCommit('main'));
        $this->assertSame($third, $this->git->resolveCommit(substr($third, 0, 10)));

        // Directories come first, then files, both alphabetically.
        $this->assertSame(['app', 'artisan', 'README.md'], array_column($this->git->tree($third), 'name'));
        $this->assertSame(['tree', 'blob', 'blob'], array_column($this->git->tree($third), 'type'));
        $this->assertSame('app/Models/Order.php', $this->git->tree($third, 'app/Models')[0]['path']);
        $this->assertNull($this->git->tree($third, 'README.md'));
        $this->assertNull($this->git->tree($third, 'missing'));

        $this->assertSame("# Test\n", $this->git->blob($third, 'README.md')['content']);
        $this->assertSame(7, $this->git->blob($third, 'README.md')['size']);
        $this->assertNull($this->git->blob($third, 'app'));

        // The last commit of a path is the one that changed it, not the newest one.
        $this->assertSame($first, $this->git->lastCommit($third, 'README.md')['sha']);
        $this->assertSame($second, $this->git->lastCommit($third, 'app')['sha']);
        $this->assertSame('Change artisan', $this->git->lastCommit($third)['subject']);
    }

    public function test_binary_and_large_files_are_not_loaded(): void
    {
        $first = $this->commit('logo.bin', "\x89PNG\x00\x01\x02");
        $second = $this->commit('big.txt', str_repeat('a', 2048), $first);

        $this->assertTrue($this->git->blob($second, 'logo.bin')['binary']);
        $this->assertNull($this->git->blob($second, 'logo.bin')['content']);

        $big = $this->git->blob($second, 'big.txt', 1024);

        $this->assertTrue($big['too_large']);
        $this->assertNull($big['content']);
        $this->assertSame(2048, $big['size']);
    }

    public function test_a_new_branch_must_not_exist_yet(): void
    {
        $first = $this->commit('README.md', 'one');
        $this->commit('README.md', 'two', $first, 'feature/x', newBranch: true);

        $this->assertEqualsCanonicalizing(['main', 'feature/x'], $this->git->branches());
        $this->assertSame($first, $this->git->resolveCommit('main'));

        $this->expectException(GitException::class);
        $this->commit('README.md', 'three', $first, 'feature/x', newBranch: true);
    }

    public function test_a_branch_that_moved_is_not_overwritten(): void
    {
        $first = $this->commit('README.md', 'one');
        $second = $this->commit('README.md', 'two', $first);

        try {
            $this->commit('README.md', 'three', $first);
            $this->fail('The stale commit should have been refused.');
        } catch (GitException) {
            $this->assertSame($second, $this->git->resolveCommit('main'));
        }
    }

    public function test_an_unchanged_file_is_not_committed(): void
    {
        $first = $this->commit('README.md', 'same');

        $this->expectException(GitException::class);
        $this->commit('README.md', 'same', $first);
    }

    public function test_paths_outside_the_repository_are_rejected(): void
    {
        $this->assertSame('', GitRepository::normalizePath('/'));
        $this->assertSame('app/Models', GitRepository::normalizePath('/app/Models/'));

        foreach (['../etc/passwd', 'app/../../x', 'app//x', './x', '.git/config', 'app/.GIT/x', "a\0b", 'a\\b'] as $path) {
            $this->assertNull(GitRepository::normalizePath($path), $path);
        }

        $this->expectException(GitException::class);
        $this->commit('.git/hooks/post-receive', 'echo pwned');
    }

    public function test_revisions_cannot_carry_git_syntax_or_options(): void
    {
        $this->commit('README.md', 'one');

        foreach (['main~1', 'main^', 'main:README.md', '--upload-pack=x', '-h', 'main..main', 'main@{0}', 'ma in', ''] as $revision) {
            $this->assertNull($this->git->resolveCommit($revision), $revision);
        }

        $this->assertTrue(GitRepository::isValidBranchName('feature/login-2'));

        foreach (['-x', 'a b', 'a..b', 'a~1', 'refs/heads/.lock', 'x.lock', ''] as $name) {
            $this->assertFalse(GitRepository::isValidBranchName($name), $name);
        }
    }

    public function test_head_follows_the_first_pushed_branch(): void
    {
        $this->commit('README.md', 'one', branch: 'develop');

        $this->assertSame('main', $this->git->headBranch());
        $this->assertSame('develop', $this->git->ensureHead());
        $this->assertSame('develop', $this->git->headBranch());
    }

    public function test_archive_streams_a_zip(): void
    {
        $commit = $this->commit('src/Hello.php', "<?php echo 'hi';\n");
        $process = $this->git->archive($commit, 'test-main');
        $process->run();

        $this->assertTrue($process->isSuccessful());
        $this->assertStringStartsWith('PK', $process->getOutput());
        $this->assertStringContainsString('test-main/src/Hello.php', $process->getOutput());
    }
}
