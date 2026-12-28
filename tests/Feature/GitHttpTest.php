<?php

namespace Tests\Feature;

use App\Enums\ProjectRole;
use App\Enums\TokenAccess;
use App\Models\AccessToken;
use App\Models\Project;
use App\Models\Repository;
use App\Models\User;
use App\Services\Git\GitRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class GitHttpTest extends TestCase
{
    use RefreshDatabase;

    private Repository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $project = Project::factory()->create(['slug' => 'shop']);
        $this->repository = $project->repositories()->create(['name' => 'api', 'slug' => 'api']);

        GitRepository::init($this->repository->storagePath())
            ->commitFile('main', null, 'README.md', "# api\n", 'Initial commit', 'Ada', 'ada@example.test');
    }

    private function tokenFor(?ProjectRole $role, ?Carbon $expiresAt = null, TokenAccess $access = TokenAccess::Git): string
    {
        $user = User::factory()->create();

        if ($role !== null) {
            $this->repository->project->addMember($user, $role);
        }

        return AccessToken::issue($user, 'test', $expiresAt, $access)[1];
    }

    private function refs(string $service, ?string $token): TestResponse
    {
        $headers = $token === null ? [] : ['Authorization' => 'Basic '.base64_encode('git:'.$token)];

        return $this->get('/git/shop/api.git/info/refs?service='.$service, $headers);
    }

    public function test_requests_without_a_token_are_asked_to_sign_in(): void
    {
        $this->refs('git-upload-pack', null)
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Basic realm="Hub", charset="UTF-8"');
    }

    public function test_unknown_and_expired_tokens_are_rejected(): void
    {
        $this->refs('git-upload-pack', 'hub_pat_not-a-real-token')->assertUnauthorized();
        $this->refs('git-upload-pack', $this->tokenFor(ProjectRole::Owner, now()->subDay()))->assertUnauthorized();
    }

    public function test_people_outside_the_project_cannot_tell_the_repository_exists(): void
    {
        $this->refs('git-upload-pack', $this->tokenFor(null))->assertNotFound();
    }

    public function test_members_can_fetch(): void
    {
        $response = $this->refs('git-upload-pack', $this->tokenFor(ProjectRole::Reporter))->assertOk();

        $this->assertSame('application/x-git-upload-pack-advertisement', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('refs/heads/main', $response->streamedContent());
    }

    public function test_only_roles_that_can_write_may_push(): void
    {
        $this->refs('git-receive-pack', $this->tokenFor(ProjectRole::Reporter))->assertForbidden();

        $response = $this->refs('git-receive-pack', $this->tokenFor(ProjectRole::Developer))->assertOk();

        $this->assertSame('application/x-git-receive-pack-advertisement', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('refs/heads/main', $response->streamedContent());
    }

    public function test_a_token_that_only_reads_fetches_and_does_not_push(): void
    {
        $token = $this->tokenFor(ProjectRole::Owner, access: TokenAccess::Read);

        $this->refs('git-upload-pack', $token)->assertOk()->streamedContent();
        $this->assertStringContainsString('only reads', $this->refs('git-receive-pack', $token)->assertForbidden()->getContent());
    }

    public function test_the_password_of_the_account_is_answered_with_what_to_use_instead(): void
    {
        $response = $this->refs('git-upload-pack', 'my-hub-password')->assertUnauthorized();

        // Git shows a message only when it is plain text.
        $this->assertStringStartsWith('text/plain', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('The password of your Hub account does not work here', $response->getContent());
        $this->assertStringContainsString(route('tokens.index'), $response->getContent());
    }

    public function test_using_a_token_records_when_it_was_last_used(): void
    {
        $token = $this->tokenFor(ProjectRole::Developer);

        $this->refs('git-upload-pack', $token)->assertOk()->streamedContent();

        $this->assertNotNull(AccessToken::findUsable($token)->last_used_at);
    }
}
