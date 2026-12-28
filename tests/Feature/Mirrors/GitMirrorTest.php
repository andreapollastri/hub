<?php

namespace Tests\Feature\Mirrors;

use App\Enums\AuditAction;
use App\Models\AuditEvent;
use App\Models\GitMirror;
use App\Models\Notice;
use App\Models\Repository;
use App\Services\Git\GitRepository;
use App\Services\Git\PushRecorder;
use App\Services\Mirrors\GitMirrors;
use App\Services\Mirrors\MirrorException;
use App\Services\Mirrors\Remote;
use App\Services\Mirrors\Remotes;
use App\Services\Webhooks\HostResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Page;
use Symfony\Component\Process\Process;
use Tests\Concerns\WithBranches;
use Tests\TestCase;

class GitMirrorTest extends TestCase
{
    use RefreshDatabase, WithBranches;

    /** What "GitHub" is here: a repository of the same disk, written by a real Git. */
    private GitRepository $there;

    private ?string $broken = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBranches();
        config(['mail.default' => 'array', 'app.url' => 'https://hub.example.test']);
        $this->there = GitRepository::init(storage_path('framework/testing/github-'.uniqid().'.git'));

        $this->app->instance(Remotes::class, new class($this->there->path, $this->broken) extends Remotes
        {
            public function __construct(private readonly string $path, private ?string &$broken) {}

            public function open(Repository $repository, GitMirror $mirror): Remote
            {
                return $this->broken === null ? new Remote($repository->git()->path, $this->path, [], 'file') : throw new MirrorException($this->broken);
            }
        });
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->there->path]))->run();
        parent::tearDown();
    }

    private function mirror(array $more = []): GitMirror
    {
        $this->actingAs($this->maintainer)->put($this->address('/integrations/mirror'), $more + ['url' => 'https://github.com/acme/shop-api', 'token' => 'github_pat_1'])->assertSessionHasNoErrors()->assertRedirect();

        return GitMirror::firstOrFail();
    }

    /** Somebody who works on GitHub. */
    private function commitThere(string $branch, string $message = 'A fix from outside', bool $new = false): string
    {
        return $this->there->commitFile($branch, $this->there->branchCommit($new ? 'main' : $branch), 'outside.php', '<?php // '.uniqid(), $message, 'Tom', 'tom@example.test', $new);
    }

    public function test_every_branch_and_tag_goes_there_and_what_changes_follows(): void
    {
        $feature = $this->commit('feature/pay', 'pay.php', "<?php\n", 'Pay');
        $git = $this->repository->git();
        (new Process(['git', '--git-dir', $git->path, '-c', 'user.name=T', '-c', 'user.email=t@example.test', 'tag', '-a', 'v1.0.0', '-m', 'One', 'main']))->mustRun();
        $mirror = $this->mirror();

        $this->assertSame($git->heads(), $this->there->heads());
        $this->assertSame(['fine', 'https://github.com/acme/shop-api.git', 'github.com/acme/shop-api'], [$mirror->state(), $mirror->url, $mirror->place()]);

        $next = $this->commit('main', 'b.php', "<?php\n", 'Next');
        $this->assertSame([$next, $feature], [$this->there->branchCommit('main'), $this->there->branchCommit('feature/pay')]);

        // Deleted here, deleted there
        $before = $git->refs();
        $git->deleteBranch('feature/pay', $feature);
        app(PushRecorder::class)->record($this->repository, $this->developer, $before);
        $this->assertSame(['main'], $this->there->branches());
        $this->assertSame(['refs/heads/main', 'refs/tags/v1.0.0'], array_keys($mirror->fresh()->refs));
    }

    public function test_a_history_rewritten_here_is_rewritten_there(): void
    {
        $first = $this->repository->git()->branchCommit('main');
        $this->commit('topic', 'a.php', '1', 'One');
        $this->mirror();

        $before = $this->repository->git()->refs();
        $this->repository->git()->deleteBranch('topic', $this->repository->git()->branchCommit('topic'));
        $rewritten = $this->repository->git()->commitFile('topic', $first, 'a.php', '2', 'One, better', 'D', 'd@example.test', true);
        app(PushRecorder::class)->record($this->repository, $this->developer, $before);

        $this->assertSame($rewritten, $this->there->branchCommit('topic'));
    }

    public function test_work_of_somebody_else_there_is_never_thrown_away_by_itself(): void
    {
        $mirror = $this->mirror();
        $theirs = $this->commitThere('main');
        $only = $this->commitThere('contrib', new: true);
        $ours = $this->commit('main', 'b.php', "<?php\n", 'Ours');

        $this->assertSame([$theirs, $only], [$this->there->branchCommit('main'), $this->there->branchCommit('contrib')]);
        $this->assertSame(['stuck', [['name' => 'main', 'tag' => false, 'why' => 'diverged', 'said' => null]]], [$mirror->refresh()->state(), GitMirrors::present($mirror)['stuck']]);

        // The other branches go on meanwhile
        $topic = $this->commit('topic', 'c.php', "<?php\n", 'Topic');
        $this->assertSame($topic, $this->there->branchCommit('topic'));

        // It moved again after the page was opened: what nobody saw is not overwritten
        $newer = $this->commitThere('main', 'One more');
        $this->actingAs($this->maintainer)->post($this->address('/integrations/mirror/sync'), ['overwrite' => true])->assertRedirect();
        $this->assertSame($newer, $this->there->branchCommit('main'));

        $this->actingAs($this->maintainer)->post($this->address('/integrations/mirror/sync'), ['overwrite' => true])->assertRedirect();
        $this->assertSame([$ours, $only, 'fine'], [$this->there->branchCommit('main'), $this->there->branchCommit('contrib'), $mirror->refresh()->state()]);
        $this->assertSame(['branches' => 'main'], AuditEvent::where('action', AuditAction::MirrorOverwritten)->latest('id')->first()->details);
        $this->actingAs($this->maintainer)->post($this->address('/integrations/mirror/sync'), ['overwrite' => true])->assertSessionHasErrors(['mirror' => 'Nothing is in the way.']);
    }

    public function test_commits_brought_here_make_it_go_on(): void
    {
        $mirror = $this->mirror();
        $this->commitThere('main');
        $this->commit('main', 'b.php', "<?php\n", 'Ours');
        $this->assertSame('stuck', $mirror->refresh()->state());

        // A person fetches from GitHub, merges and pushes here
        $git = $this->repository->git();
        $before = $git->refs();
        $run = fn (string ...$args) => trim((new Process(['git', '--git-dir', $git->path, '-c', 'user.name=T', '-c', 'user.email=t@example.test', ...$args]))->mustRun()->getOutput());
        $run('fetch', '--quiet', $this->there->path, 'main');
        $tree = $run('merge-tree', '--write-tree', 'main', 'FETCH_HEAD');
        $run('update-ref', 'refs/heads/main', $run('commit-tree', $tree, '-p', 'main', '-p', 'FETCH_HEAD', '-m', 'Bring the fix of Tom'));
        app(PushRecorder::class)->record($this->repository, $this->maintainer, $before);

        $this->assertSame(['fine', $git->branchCommit('main')], [$mirror->refresh()->state(), $this->there->branchCommit('main')]);
    }

    public function test_only_the_branches_asked_for_go_and_never_the_ones_of_the_deployments(): void
    {
        $this->commit('release/1.0', 'a.php', '1', 'Release');
        $this->commit('secret-idea', 'a.php', '2', 'Idea');
        $this->commit('hub/production', 'a.php', '3', 'Live');
        $this->repository->environments()->make(['name' => 'production'])->forceFill(['settings' => ['server' => 'prod-01', 'app' => 'shop']])->save();

        $mirror = $this->mirror(['branches' => 'main, release/*', 'tags' => false]);
        $this->assertSame(['main', 'release/1.0'], $this->there->branches());
        $this->assertSame([['main', 'release/*'], false], [$mirror->branches, $mirror->tags]);

        // Fewer of them: what is there stays, and is not looked after any more
        $this->mirror(['branches' => ['main'], 'token' => null]);
        $this->assertSame(['main', 'release/1.0'], $this->there->branches());
        $this->mirror(['branches' => null, 'token' => null]);
        $this->assertSame(['main', 'release/1.0', 'secret-idea'], $this->there->branches());
    }

    public function test_the_first_branch_of_an_empty_repository_is_the_default_one(): void
    {
        $this->commit('aaa', 'a.php', '1', 'Alphabetically first');
        $hook = $this->there->path.'/hooks/post-receive';
        file_put_contents($hook, "#!/bin/sh\necho call >> \"\$GIT_DIR/calls\"\ncat >> \"\$GIT_DIR/calls\"\n");
        chmod($hook, 0755);
        $this->mirror();

        $calls = array_map(fn (string $line) => explode(' ', $line)[2] ?? $line, file($this->there->path.'/calls', FILE_IGNORE_NEW_LINES));
        $this->assertSame(['call', 'refs/heads/main', 'call', 'refs/heads/aaa'], $calls);
    }

    public function test_what_the_other_side_refuses_is_said_with_its_words(): void
    {
        $hook = $this->there->path.'/hooks/update';
        file_put_contents($hook, "#!/bin/sh\n[ \"\$1\" = refs/heads/main ] && { echo 'main is protected' >&2; exit 1; }\nexit 0\n");
        chmod($hook, 0755);
        $topic = $this->commit('topic', 'a.php', '1', 'Topic');
        $mirror = $this->mirror();

        $this->assertSame($topic, $this->there->branchCommit('topic'));
        $this->assertSame([['name' => 'main', 'tag' => false, 'why' => 'refused', 'said' => 'hook declined']], GitMirrors::present($mirror)['stuck']);
        $this->assertSame(['refs/heads/topic'], array_keys($mirror->refs));
    }

    public function test_a_host_that_is_down_is_tried_again_and_becomes_news_after_a_while(): void
    {
        $mirror = $this->mirror();
        $this->broken = 'github.com does not answer.';
        $next = $this->commit('main', 'b.php', "<?php\n", 'Next');
        $mirror->refresh();
        $this->assertSame(['failed', 'github.com does not answer.', 1], [$mirror->state(), $mirror->error, $mirror->failures]);
        $this->assertSame(10, (int) round(now()->diffInMinutes($mirror->retry_at)));
        $this->assertSame(0, Notice::where('topic', 'mirrors')->count());

        $this->artisan('hub:mirrors');
        $this->assertSame(1, $mirror->refresh()->failures);

        foreach ([11, 21] as $minutes) {
            $this->travel($minutes)->minutes();
            $this->artisan('hub:mirrors');
        }

        $this->assertSame(3, $mirror->refresh()->failures);
        $this->assertEqualsCanonicalizing([$this->owner->id, $this->maintainer->id], Notice::where('topic', 'mirrors')->pluck('user_id')->all());

        // Once is enough, until it has worked again
        $this->travel(50)->minutes();
        $this->artisan('hub:mirrors');
        $this->assertSame(2, Notice::where('topic', 'mirrors')->count());

        $this->broken = null;
        $this->travel(90)->minutes();
        $this->artisan('hub:mirrors');
        $this->assertSame(['fine', 0, null, $next], [$mirror->refresh()->state(), $mirror->failures, $mirror->told_at, $this->there->branchCommit('main')]);
    }

    public function test_once_a_night_every_copy_is_looked_at(): void
    {
        $mirror = $this->mirror();
        $this->commitThere('main');
        $this->artisan('hub:mirrors');
        $this->assertSame('fine', $mirror->refresh()->state());
        $this->artisan('hub:mirrors', ['--all' => true]);
        $this->assertSame('stuck', $mirror->refresh()->state());
        $this->assertSame(['The copy of shop/api is behind', '- main has commits there that are not here'], [Notice::firstWhere('topic', 'mirrors')->item['title'], Notice::firstWhere('topic', 'mirrors')->item['quote']]);
    }

    public function test_who_manages_the_repository_looks_after_it(): void
    {
        foreach ([$this->developer, $this->reporter] as $person) {
            $this->actingAs($person)->put($this->address('/integrations/mirror'), ['url' => 'https://github.com/acme/shop-api', 'token' => 'x'])->assertForbidden();
        }

        $mirror = $this->mirror();
        $this->assertNotSame('github_pat_1', DB::table('git_mirrors')->value('token'));

        $this->actingAs($this->owner)->get($this->address('/integrations'))->assertInertia(fn (Page $page) => $page
            ->where('mirror.place', 'github.com/acme/shop-api')->where('mirror.state', 'fine')->where('mirror.created_by', 'Maintainer')->missing('mirror.token'));
        $this->actingAs($this->developer)->delete($this->address('/integrations/mirror'))->assertForbidden();
        $this->actingAs($this->owner)->delete($this->address('/integrations/mirror'))->assertRedirect();

        $this->assertNull($mirror->fresh());
        $this->assertSame(['main'], $this->there->branches());
        $this->assertSame([AuditAction::MirrorAdded, AuditAction::MirrorRemoved], AuditEvent::where('action', 'like', 'mirror.%')->orderBy('id')->pluck('action')->all());
        $this->commit('main', 'b.php', "<?php\n", 'Not for GitHub');
        $this->assertSame(1, count($this->there->commits('main', 5)));
    }

    public function test_the_address_and_the_token_are_checked_before_anything_is_kept(): void
    {
        $this->actingAs($this->owner);
        $save = fn (array $input) => $this->put($this->address('/integrations/mirror'), $input + ['token' => 'x']);

        foreach (['http://github.com/a/b', 'https://github.com/a', 'https://github.com/a/b/tree/main', 'https://tom:pw@github.com/a/b', 'https://localhost/a/b', 'https://10.0.0.4/a/b', 'https://hub.example.test/git/shop/api', 'file:///etc', 'https://github.com/a/b?x=1', '--upload-pack=x'] as $url) {
            $save(['url' => $url])->assertSessionHasErrors('url');
        }

        $save(['url' => 'https://github.com/a/b', 'token' => 'with space'])->assertSessionHasErrors('token');
        $save(['url' => 'https://github.com/a/b', 'token' => ''])->assertSessionHasErrors('token');
        $save(['url' => 'https://github.com/a/b', 'branches' => 'ma^in'])->assertSessionHasErrors('branches.0');
        $this->broken = 'github.com does not accept the token: it is wrong.';
        $save(['url' => 'https://github.com/a/b'])->assertSessionHasErrors('token');
        $this->assertSame(0, GitMirror::count());

        $this->broken = null;
        $save(['url' => 'git@github.com:a/b.git'])->assertSessionHasNoErrors();
        $this->assertSame('https://github.com/a/b.git', GitMirror::value('url'));
        // Another place never gets the token of the first one
        $save(['url' => 'https://gitlab.com/a/b', 'token' => null])->assertSessionHasErrors('token');
    }

    public function test_the_token_travels_in_the_environment_to_the_address_that_was_checked(): void
    {
        $this->mock(HostResolver::class, fn ($resolver) => $resolver->shouldReceive('resolve')->andReturn(['140.82.121.3', '2606:50c0::1'], ['192.168.1.4']));
        $mirror = (new GitMirror(['url' => 'https://github.com/a/b.git', 'token' => 'secret']))->setRelation('repository', $this->repository);
        $remotes = $this->app->build(Remotes::class);

        $config = (new \ReflectionProperty(Remote::class, 'config'))->getValue($remotes->open($this->repository, $mirror));
        $this->assertSame('Authorization: Basic '.base64_encode('x-access-token:secret'), $config['http.extraHeader']);
        $this->assertSame(['github.com:443:140.82.121.3,[2606:50c0::1]', 'false'], [$config['http.curloptResolve'], $config['http.followRedirects']]);

        $this->expectExceptionMessage('private network');
        $remotes->open($this->repository, $mirror);
    }

    public function test_a_repository_that_goes_away_takes_its_mirror_and_not_the_copy(): void
    {
        $this->mirror();
        $this->actingAs($this->owner)->session(['auth.password_confirmed_at' => time()])->delete($this->address('/settings'), ['confirmation' => 'api'])->assertRedirect();
        $this->assertSame([0, ['main']], [GitMirror::count(), $this->there->branches()]);
    }
}
