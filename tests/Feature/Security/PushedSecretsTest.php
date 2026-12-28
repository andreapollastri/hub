<?php

namespace Tests\Feature\Security;

use App\Enums\AuditAction;
use App\Enums\ProjectRole;
use App\Models\AuditEvent;
use App\Services\Git\BranchRules;
use App\Services\Git\PushRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\Process;
use Tests\Concerns\WithBranches;
use Tests\TestCase;

class PushedSecretsTest extends TestCase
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

    private function commitFile(string $path, string $content): void
    {
        @mkdir(dirname($this->clone.'/'.$path), recursive: true);
        file_put_contents($this->clone.'/'.$path, $content);
        $this->git(['add', '-A'], $this->clone);
        $this->assertTrue($this->git(['commit', '--quiet', '-m', 'Change'], $this->clone)->isSuccessful());
    }

    private function push(string ...$args): Process
    {
        $lines = ['#!/bin/sh'];

        foreach (BranchRules::environment($this->repository, ProjectRole::Developer, $this->developer) as $name => $value) {
            $lines[] = 'export '.$name.'='.escapeshellarg($value);
        }

        file_put_contents($this->clone.'.sh', implode("\n", [...$lines, 'exec git receive-pack "$@"', '']));
        chmod($this->clone.'.sh', 0755);

        return $this->git(['push', '--receive-pack='.$this->clone.'.sh', 'origin', ...$args], $this->clone);
    }

    private function key(): string
    {
        return 'sk_'.'live_aZ3kP9xQ7mN2vB8cR5tY1wL6';
    }

    public function test_a_push_with_a_secret_is_not_taken(): void
    {
        $this->commitFile('config/my pay.php', "<?php\n\nreturn ['key' => '".$this->key()."'];\n");
        // Taken away in the next commit, and in the history all the same
        $this->commitFile('config/my pay.php', "<?php\n\nreturn ['key' => env('PAY')];\n");

        $refused = $this->push('main:refs/heads/fix');
        $this->assertFalse($refused->isSuccessful());
        $this->assertStringContainsString('config/my pay.php:3  A secret key of Stripe  sk_live_aZ••••••  in commit', $refused->getErrorOutput());
        $this->assertStringNotContainsString($this->key(), $refused->getErrorOutput());
        $this->assertSame(['main'], $this->repository->git()->branches());

        $this->repository->update(['refuse_secrets' => false]);
        $this->repository->forceFill(['refuse_secrets' => false])->save();
        $this->assertTrue($this->push('main:refs/heads/fix')->isSuccessful());
    }

    public function test_who_pushes_can_say_that_it_is_not_one(): void
    {
        $this->commitFile('a.php', "<?php\n\$key = '".$this->key()."'; // hub:ignore, of the documentation\n");
        $this->assertTrue($this->push('main')->isSuccessful());

        $this->commitFile('b.php', "<?php\n\$key = '".$this->key()."';\n");
        $before = $this->repository->git()->refs();
        $this->assertFalse($this->push('main')->isSuccessful());
        $this->assertTrue($this->push('-o', 'secrets=allow', 'main')->isSuccessful());

        app(PushRecorder::class)->record($this->repository, $this->developer, $before);
        $line = AuditEvent::where('action', AuditAction::SecretAllowed)->sole();
        $this->assertSame([$this->developer->id, 'A secret key of Stripe · b.php:2'], [$line->user_id, $line->subject]);
        $this->assertSame([], glob($this->repository->storagePath().'/hub-secrets-*'));

        // What is there already does not refuse the next push
        $this->commitFile('c.php', "<?php\n");
        $this->assertTrue($this->push('main')->isSuccessful());
        $this->assertTrue($this->push('main:refs/heads/copy', 'main:refs/tags/v1')->isSuccessful());
        $this->assertTrue($this->push(':copy')->isSuccessful());
    }

    public function test_the_web_editor_asks_first(): void
    {
        $git = $this->repository->git();
        $send = fn (array $more = []) => $this->actingAs($this->developer)->put($this->address('/edit/main/app.php'), $more + [
            'content' => "<?php\n\nkey('".$this->key()."');\n", 'message' => 'Key', 'target' => 'current', 'base' => $git->branchCommit('main'),
        ]);

        $send()->assertSessionHasErrors(['secrets' => 'A secret key of Stripe on line 3. Once it is in the history, everybody who reads the code has it.']);
        $this->assertStringNotContainsString('key', $git->blob('main', 'app.php')['content']);

        $send(['allow_secrets' => true])->assertSessionHasNoErrors();
        $this->assertStringContainsString('key', $git->blob('main', 'app.php')['content']);
        $this->assertSame('A secret key of Stripe · app.php:3', AuditEvent::where('action', AuditAction::SecretAllowed)->sole()->subject);

        // The line is there: changing another one is no reason to ask again
        $send(['content' => "<?php\n\nkey('".$this->key()."');\n// More\n", 'base' => $git->branchCommit('main')])->assertSessionHasNoErrors();
    }
}
