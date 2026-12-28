<?php

namespace Tests\Feature;

use App\Enums\ProjectRole;
use App\Models\Project;
use App\Models\Repository;
use App\Models\SshKey;
use App\Models\User;
use App\Models\Webhook;
use App\Services\Git\GitRepository;
use App\Services\Ssh\GitCommand;
use App\Services\Ssh\GitProcess;
use App\Services\Ssh\PublicKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SshTest extends TestCase
{
    use RefreshDatabase;

    private const ED25519 = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIIDJrQXuGgT9KRhBUAIWxBvoTLiDsfhf9RUd2Dj1EdLk sara@laptop';

    private const ED25519_FINGERPRINT = 'SHA256:Ix0Q4RgQtPedP2M8MtZ9uctEbmdN2zqdJD/hWR4irAU';

    private const RSA_1024 = 'ssh-rsa AAAAB3NzaC1yc2EAAAADAQABAAAAgQDAV9RGgdobwjGy90Y6yIdTpzhw8qebSaF5+qDV+sisQALVrEo5lNbf+RdKGi62Q34KT9KGJbNCRm5BIpTBlgU77n1VnmZSsE521LyDAosfAQD6ySBJVxCOSaYh4M1QxzjVbS1SIuyjrxSdSsoukFkdwskBz/YPTPqOTAlftN9TZw== old';

    private const RSA_2048 = 'ssh-rsa AAAAB3NzaC1yc2EAAAADAQABAAABAQCgvCtbeRnPrRg8CkDcMnyWnXKmjCAokqtkXpCKDx4Ixk7np2dSeBpX44wSL07Osle+kI9ff5tAW+vf7vE5RotzsXmwi89wwK1+umHjoqKMZJjUDmBkirJfSAuwPoXftVnq+aTXeasa5fAVYFRmaO/sXrlV9HLF1HcrGheTQfoE7wr5COq+g6NG0I9rtHmSu3Zwh2YgMDcSGdhdq9PEWeUBpra1y1bwHBo4KzYywNWJuKoCbXvFhgmNwFM5iNDa0yV9XI/g1aRYPOwbpTFQGRY9MoMUBD4AxEEIXUBBV4xLgETqkJoVGnl/yi4m+39k7dD4Oh0FvZtw/6nSJy4mRvhF rsa';

    private const RSA_2048_FINGERPRINT = 'SHA256:qMSSBmTAWLBMrYZnOf1rPL0lNWpnWABkWLRZswXJ9CY';

    private const ECDSA = 'ecdsa-sha2-nistp256 AAAAE2VjZHNhLXNoYTItbmlzdHAyNTYAAAAIbmlzdHAyNTYAAABBBIJw8jffFaJKgzSMSBYHacw8ReAqIK83kar0JQbHouB29doaZaUx41eZ9+8/SwBrvSyMpB77DzZOMOXJ+Pf56DE=';

    private const ECDSA_FINGERPRINT = 'SHA256:MY4bdUTfB3dnqsc1bDrRkhvrAPhZl04TdqafaZDYcr0';

    private Repository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        config(['hub.ssh.enabled' => true, 'app.url' => 'https://hub.example.test']);

        $project = Project::factory()->create(['slug' => 'shop', 'name' => 'Shop']);
        $this->repository = $project->repositories()->create(['name' => 'api', 'slug' => 'api', 'default_branch' => 'main']);

        GitRepository::init($this->repository->storagePath())
            ->commitFile('main', null, 'README.md', "# api\n", 'Initial commit', 'Ada', 'ada@example.test');
    }

    protected function tearDown(): void
    {
        putenv('SSH_ORIGINAL_COMMAND');
        putenv('GIT_PROTOCOL');
        putenv('HUB_SSH_CLIENT');

        parent::tearDown();
    }

    private function keyOf(?ProjectRole $role): SshKey
    {
        $user = User::factory()->create(['name' => 'Sara', 'email' => 'sara@example.test']);

        if ($role !== null) {
            $this->repository->project->addMember($user, $role);
        }

        $key = PublicKey::parse(self::ED25519);

        return $user->sshKeys()->create(['name' => 'laptop', 'type' => $key->type, 'public_key' => $key->data, 'fingerprint' => $key->fingerprint()]);
    }

    /**
     * What a person's Git gets for this command, with a Git of ours in the middle that notes what it was asked to do.
     *
     * @param  (\Closure(): void)|null  $push  what the push does to the repository
     * @return array{0: int, 1: string, 2: list<array{0: string, 1: string, 2: string}>} the exit code, the message, and the runs of Git
     */
    private function ask(SshKey $key, string $command, ?\Closure $push = null): array
    {
        $git = new class($push) extends GitProcess
        {
            /** @var list<array{0: string, 1: string, 2: string}> */
            public array $runs = [];

            public function __construct(private readonly ?\Closure $push) {}

            public function run(string $program, string $path, string $protocol): int
            {
                $this->runs[] = [$program, $path, $protocol];
                ($this->push)?->__invoke();

                return 0;
            }
        };
        $this->app->instance(GitProcess::class, $git);
        putenv('SSH_ORIGINAL_COMMAND='.$command);

        $code = Artisan::call('hub:ssh-serve', ['key' => $key->id]);

        return [$code, Artisan::output(), $git->runs];
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function keys(): array
    {
        return [
            'Ed25519' => [self::ED25519, 'ssh-ed25519', self::ED25519_FINGERPRINT, 'sara@laptop'],
            'RSA' => ['  '.self::RSA_2048."\n", 'ssh-rsa', self::RSA_2048_FINGERPRINT, 'rsa'],
            'ECDSA, without a comment' => [self::ECDSA, 'ecdsa-sha2-nistp256', self::ECDSA_FINGERPRINT, ''],
        ];
    }

    #[DataProvider('keys')]
    public function test_a_public_key_is_read_as_ssh_keygen_reads_it(string $line, string $type, string $fingerprint, string $comment): void
    {
        $key = PublicKey::parse($line);

        $this->assertSame([$type, $fingerprint, $comment], [$key->type, $key->fingerprint(), $key->comment]);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function badKeys(): array
    {
        [$type, $data] = explode(' ', self::ED25519);

        return [
            'a private key' => ["-----BEGIN OPENSSH PRIVATE KEY-----\nabc\n-----END OPENSSH PRIVATE KEY-----", 'private key'],
            'a word' => ['hello', 'whole line'],
            'two keys' => [self::ED25519."\n".self::ECDSA, 'whole line'],
            'a line with options' => ['command="sh" '.self::ED25519, 'starts with something else'],
            'an old type' => ['ssh-dss AAAA', 'starts with something else'],
            'cut in the middle' => [$type.' '.substr($data, 0, 40), 'damaged'],
            'not base64' => [$type.' "$(id)"', 'damaged'],
            'one type that says it is another' => ['ssh-rsa '.$data, 'damaged'],
            'a short RSA key' => [self::RSA_1024, 'shorter than 2048 bits'],
        ];
    }

    #[DataProvider('badKeys')]
    public function test_anything_else_is_refused_with_the_reason(string $text, string $reason): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($reason);

        PublicKey::parse($text);
    }

    public function test_a_person_adds_and_deletes_a_key(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])->post('/settings/ssh-keys', ['key' => self::ED25519])->assertRedirect('/settings/ssh-keys')->assertSessionHasNoErrors();
        $this->post('/settings/ssh-keys', ['key' => self::ED25519])->assertSessionHasErrors(['key' => 'You added this key already, as "sara@laptop".']);
        $this->post('/settings/ssh-keys', ['key' => 'nonsense'])->assertSessionHasErrors('key');

        $this->get('/settings/ssh-keys')->assertInertia(fn (Assert $page) => $page
            ->component('settings/ssh-keys')
            ->where('login', 'git@hub.example.test')
            ->where('has_ssh_keys', true)
            ->has('keys', 1)
            ->where('keys.0.name', 'sara@laptop')
            ->where('keys.0.fingerprint', self::ED25519_FINGERPRINT));

        $other = User::factory()->create();
        $this->actingAs($other)->post('/settings/ssh-keys', ['key' => self::ED25519])->assertSessionHasErrors('key');
        $this->delete('/settings/ssh-keys/'.SshKey::sole()->id)->assertNotFound();

        $this->actingAs($user)->delete('/settings/ssh-keys/'.SshKey::sole()->id)->assertRedirect('/settings/ssh-keys');
        $this->assertSame(0, SshKey::count());
    }

    public function test_sshd_gets_a_line_for_a_key_hub_knows_and_nothing_for_the_others(): void
    {
        $key = $this->keyOf(null);
        [$type, $data] = explode(' ', self::ED25519);

        Artisan::call('hub:ssh-keys', ['type' => $type, 'key' => $data]);
        $this->assertSame('command="/usr/local/lib/hub/ssh-serve '.$key->id.'",restrict '.$type.' '.$data."\n", Artisan::output());

        [$type, $data] = explode(' ', self::ECDSA);
        Artisan::call('hub:ssh-keys', ['type' => $type, 'key' => $data]);
        $this->assertSame('', Artisan::output());
    }

    public function test_nobody_gets_in_while_ssh_is_off(): void
    {
        $key = $this->keyOf(ProjectRole::Owner);
        [$type, $data] = explode(' ', self::ED25519);
        config(['hub.ssh.enabled' => false]);

        Artisan::call('hub:ssh-keys', ['type' => $type, 'key' => $data]);
        $this->assertSame('', Artisan::output());

        [$code, , $runs] = $this->ask($key, "git-upload-pack 'shop/api.git'");
        $this->assertSame([1, []], [$code, $runs]);
    }

    public function test_the_commands_of_git_are_understood_and_no_other(): void
    {
        foreach (["git-upload-pack 'shop/api.git'", "git-upload-pack '/shop/api.git'", 'git upload-pack shop/api', "git-upload-pack 'shop/api.git/'"] as $asked) {
            $command = GitCommand::parse($asked);
            $this->assertSame(['upload-pack', 'shop', 'api', false], [$command?->program, $command?->project, $command?->repository, $command?->writes()], $asked);
        }

        $this->assertTrue(GitCommand::parse("git-receive-pack 'shop/my.site.git'")?->writes());
        $this->assertSame('my.site', GitCommand::parse("git-receive-pack 'shop/my.site.git'")->repository);

        foreach (['sh', 'ls -la', "git-upload-pack 'shop/api.git'; id", "git-upload-pack '../../etc'", "git-upload-pack '--exec=id/api.git'", "git-upload-pack 'shop/api.git' 'x'", 'git-shell -c id', "git-upload-pack 'shop/sub/api.git'", "git-upload-pack 'shop/api.git'\nid"] as $asked) {
            $this->assertNull(GitCommand::parse($asked), $asked);
        }
    }

    public function test_a_member_clones(): void
    {
        $key = $this->keyOf(ProjectRole::Reporter);
        putenv('GIT_PROTOCOL=version=2');
        putenv('HUB_SSH_CLIENT=203.0.113.7');

        [$code, $message, $runs] = $this->ask($key, "git-upload-pack 'shop/api.git'");

        $this->assertSame([0, ''], [$code, $message]);
        $this->assertSame([['upload-pack', $this->repository->storagePath(), 'version=2']], $runs);
        $this->assertNotNull($key->fresh()->last_used_at);
        $this->assertDatabaseHas('audit_events', ['action' => 'code.fetched', 'user_id' => $key->user_id, 'door' => 'ssh', 'ip' => '203.0.113.7']);
    }

    public function test_the_role_decides_as_it_does_everywhere_else(): void
    {
        [$code, $message, $runs] = $this->ask($this->keyOf(ProjectRole::Reporter), "git-receive-pack 'shop/api.git'");
        $this->assertSame([1, []], [$code, $runs]);
        $this->assertStringContainsString('You are a reporter of Shop: you can clone and fetch, not push.', $message);
    }

    public function test_a_stranger_cannot_tell_whether_a_repository_exists(): void
    {
        $key = $this->keyOf(null);

        [$code, $theirs, $runs] = $this->ask($key, "git-upload-pack 'shop/api.git'");
        [, $nowhere] = $this->ask($key, "git-upload-pack 'nowhere/api.git'");

        $this->assertSame([1, []], [$code, $runs]);
        $this->assertSame($nowhere, $theirs);
    }

    public function test_there_is_no_shell(): void
    {
        $key = $this->keyOf(ProjectRole::Owner);

        [$code, $message] = $this->ask($key, '');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Hi Sara! The key "laptop" works.', $message);

        [$code, $message, $runs] = $this->ask($key, 'cat /etc/passwd');
        $this->assertSame([1, []], [$code, $runs]);
        $this->assertStringContainsString('Only Git works here', $message);
    }

    public function test_a_push_does_what_it_does_over_https(): void
    {
        config(['hub.webhooks.allow_local' => true]);
        Http::fake(['*' => Http::response()]);
        $key = $this->keyOf(ProjectRole::Developer);
        Webhook::register($this->repository, $key->user, ['url' => 'https://ci.example.test/hook', 'secret' => 'a-long-enough-secret']);

        [$code] = $this->ask($key, "git-receive-pack 'shop/api.git'", fn () => $this->repository->git()
            ->commitFile('main', $this->repository->git()->resolveCommit('main'), 'a.txt', "a\n", 'Add a', 'Sara', 'sara@example.test'));

        $this->assertSame(0, $code);
        $this->assertNotNull($this->repository->fresh()->pushed_at);
        $this->assertDatabaseHas('audit_events', ['action' => 'code.pushed', 'user_id' => $key->user_id, 'door' => 'ssh', 'subject' => 'main']);
        Http::assertSent(fn (Request $request) => $request['ref'] === 'refs/heads/main' && $request['pusher'] === ['name' => 'Sara'] && $request['head_commit']['subject'] === 'Add a');
    }

    public function test_a_push_that_moved_nothing_is_not_a_push(): void
    {
        $this->ask($this->keyOf(ProjectRole::Developer), "git-receive-pack 'shop/api.git'");

        $this->assertNull($this->repository->fresh()->pushed_at);
    }

    public function test_the_address_follows_the_port(): void
    {
        $user = $this->keyOf(ProjectRole::Owner)->user;

        $this->actingAs($user)->get('/projects/shop/api')->assertInertia(fn (Assert $page) => $page->where('repository.ssh_url', 'git@hub.example.test:shop/api.git'));

        config(['hub.ssh.port' => 2222]);
        $this->get('/projects/shop/api')->assertInertia(fn (Assert $page) => $page->where('repository.ssh_url', 'ssh://git@hub.example.test:2222/shop/api.git'));

        config(['hub.ssh.enabled' => false]);
        $this->get('/projects/shop/api')->assertInertia(fn (Assert $page) => $page->where('repository.ssh_url', null));
    }
}
