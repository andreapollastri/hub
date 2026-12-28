<?php

namespace Tests\Feature;

use App\Enums\NoticeTopic;
use App\Enums\PipelineStatus;
use App\Enums\ProjectRole;
use App\Models\Notice;
use App\Models\PipelineRun;
use App\Models\PullRequest;
use App\Models\User;
use App\Notifications\News;
use App\Services\People\Memberships;
use App\Services\Pipelines\PipelineTrigger;
use App\Services\PullRequests\PullRequests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Mime\Email;
use Tests\Concerns\WithPipelines;
use Tests\TestCase;

class NoticesTest extends TestCase
{
    use RefreshDatabase, WithPipelines;

    private User $sara;

    private User $marco;

    private User $luca;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-12 10:00:00');
        $this->setUpPipelines();
        [$this->sara, $this->marco, $this->luca] = [$this->named('Sara', ProjectRole::Owner), $this->named('Marco', ProjectRole::Maintainer), $this->named('Luca', ProjectRole::Developer)];
        $this->commit('one', 'Add one', 'fix', 'one.txt');
    }

    private function named(string $name, ProjectRole $role): User
    {
        $user = User::factory()->create(['name' => $name, 'email' => strtolower($name).'@example.test']);
        $this->project->addMember($user, $role);

        return $user;
    }

    private function open(array $data = []): PullRequest
    {
        return app(PullRequests::class)->open($this->repository, $this->sara, $data + ['title' => 'Add one', 'source' => 'fix', 'target' => 'main']);
    }

    private function ran(User $by, PipelineStatus $status, string $ref = 'main'): PipelineRun
    {
        $run = PipelineRun::start($this->repository, $by->exists ? $by : null, ['trigger' => 'push', 'ref' => $ref, 'ref_type' => 'branch', 'commit_sha' => str_repeat('a', 40), 'commit_subject' => 'Change it', 'status' => PipelineStatus::Running]);
        $run->finish($status);

        return $run;
    }

    /** @return list<array{0: string, 1: string}> who, and about what */
    private function waiting(): array
    {
        return Notice::with('user')->orderBy('id')->get()->map(fn (Notice $notice) => [$notice->user->name, $notice->topic->value, $notice->item['line']])->all();
    }

    public function test_a_conversation_becomes_one_email_to_who_is_in_it(): void
    {
        $pull = $this->open(['reviewers' => [$this->marco->id], 'description' => 'Please look']);
        $this->assertSame([['Marco', 'reviews', 'Sara opened it and asks for your review.']], $this->waiting());
        $this->travel(2)->minutes();
        $this->artisan('hub:notices')->expectsOutput('1 email sent.')->assertSuccessful();
        $this->assertSame(0, Notice::count());

        Notification::fake();
        $pulls = app(PullRequests::class);
        $pulls->comment($pull, $this->marco, ['body' => 'Why one?', 'path' => 'one.txt', 'side' => 'new', 'line' => 1]);
        $this->travel(60)->seconds();
        $pulls->review($pull, $this->marco, ['verdict' => 'changes', 'body' => 'Not yet']);

        // The conversation is not over
        $this->travel(60)->seconds();
        $this->artisan('hub:notices');
        Notification::assertNothingSent();

        $this->travel(60)->seconds();
        $this->artisan('hub:notices');
        Notification::assertCount(1);
        Notification::assertSentTo($this->sara, News::class, function (News $news) {
            $this->assertSame(['Marco commented on', 'Marco asks for changes.'], array_column($news->items, 'line'));
            $this->assertSame('[shop/api] Add one (#1)', $news->toMail($this->sara)->subject);

            return $news->items[0]['where'] === 'one.txt:1';
        });
    }

    public function test_the_words_of_others_cannot_pretend_to_be_of_hub(): void
    {
        $pull = $this->open(['reviewers' => [$this->marco->id]]);
        Notice::query()->delete();
        app(PullRequests::class)->comment($pull, $this->marco, ['body' => "[Sign in again](https://evil.example)\n\n<a href=\"https://evil.example\">here</a>"]);
        $this->travel(2)->minutes();
        $this->artisan('hub:notices');

        /** @var Email $email */
        $email = Mail::getSymfonyTransport()->messages()->last()->getOriginalMessage();
        $this->assertSame('sara@example.test', $email->getTo()[0]->getAddress());
        $this->assertStringNotContainsString('href="https://evil.example"', (string) $email->getHtmlBody());
        $this->assertStringContainsString('&lt;a href=', (string) $email->getHtmlBody());
        $this->assertStringContainsString('> [Sign in again](https://evil.example)', (string) $email->getTextBody());
        $this->assertStringContainsString('http://localhost/settings/notifications', (string) $email->getTextBody());
        $this->assertSame('<pull-'.$pull->id.'@localhost>', $email->getHeaders()->get('References')->getBodyAsString());
    }

    public function test_a_pipeline_is_news_when_it_breaks_and_when_it_works_again(): void
    {
        $this->ran($this->luca, PipelineStatus::Passed);
        $this->ran($this->luca, PipelineStatus::Canceled);
        $this->assertSame([], $this->waiting());

        $broken = $this->ran($this->luca, PipelineStatus::Failed);
        $this->ran($this->luca, PipelineStatus::Passed, 'other');
        $this->ran($this->luca, PipelineStatus::Passed);
        $this->ran($this->luca, PipelineStatus::Passed);
        $this->assertSame([
            ['Luca', '[shop/api] Pipeline failed on main: Change it'],
            ['Luca', '[shop/api] Pipeline works again on main: Change it'],
        ], Notice::with('user')->orderBy('id')->get()->map(fn (Notice $notice) => [$notice->user->name, $notice->item['subject']])->all());
        $this->assertSame('http://localhost/projects/shop/api/pipelines/'.$broken->number, Notice::first()->item['url']);

        // One that starts by the clock belongs to who looks after the project
        Notice::query()->delete();
        $this->ran(new User, PipelineStatus::Failed, 'nightly');
        $this->assertSame(['Sara', 'Marco'], array_column($this->waiting(), 0));
    }

    public function test_an_email_says_what_failed(): void
    {
        $this->actingAs($this->sara);
        $commit = $this->commit("stages:\n  test:\n    - run: { name: Tests, command: 'echo \"::error file=a.php,line=3::Not so\"; exit 1' }\n");
        app(PipelineTrigger::class)->start($this->repository, $this->luca, 'main', 'branch', $commit, 'push');

        $this->assertSame("Tests failed\n- Not so (a.php:3)", Notice::sole()->item['quote']);
    }

    public function test_everybody_chooses_what_they_hear_of(): void
    {
        $this->actingAs($this->luca)->get('/settings/notifications')->assertInertia(fn ($page) => $page->where('topics.0.on', true)->where('topics.2.on', false)->where('projects.0.on', true)->where('mail_works', true));
        $this->put('/settings/notifications', ['topics' => ['new_pulls', 'default_branch'], 'projects' => [$this->project->id]])->assertRedirect('/settings/notifications');

        $this->open();
        $this->ran($this->luca, PipelineStatus::Failed);
        $this->assertSame([['Luca', 'new_pulls'], ['Luca', 'default_branch']], array_map(fn (array $row) => array_slice($row, 0, 2), $this->waiting()));

        // A project that stays quiet
        Notice::query()->delete();
        $this->put('/settings/notifications', ['topics' => array_column(NoticeTopic::cases(), 'value'), 'projects' => []])->assertSessionHasNoErrors();
        $this->ran($this->luca, PipelineStatus::Failed);
        $this->assertSame([], $this->waiting());
        $this->put('/settings/notifications', ['topics' => ['nonsense'], 'projects' => []])->assertSessionHasErrors('topics.0');
    }

    public function test_who_left_the_project_reads_nothing_more_of_it(): void
    {
        $this->open(['reviewers' => [$this->marco->id]]);
        $this->actingAs($this->sara);
        app(Memberships::class)->set($this->project, $this->luca, ProjectRole::Reporter);
        app(Memberships::class)->remove($this->project, $this->marco, $this->sara);
        $this->assertSame([['Luca', 'membership', 'Sara made you a reporter. You were a developer.'], ['Marco', 'membership', 'Sara removed you from the project.']], array_slice($this->waiting(), 1));

        Notification::fake();
        $this->travel(2)->minutes();
        $this->artisan('hub:notices');
        Notification::assertCount(2);
        Notification::assertSentTo($this->marco, News::class, fn (News $news) => $news->topic === NoticeTopic::Membership);
        $this->assertSame(0, Notice::count());
    }

    public function test_an_email_that_cannot_leave_tries_again_for_a_day(): void
    {
        $this->ran($this->luca, PipelineStatus::Failed);
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);
        Mail::purge();
        $this->artisan('hub:notices')->assertSuccessful();
        $this->assertSame(1, Notice::count());

        $this->travel(25)->hours();
        $this->artisan('hub:notices');
        $this->assertSame(0, Notice::count());

        // Without a mail server nothing is put aside
        config(['mail.default' => 'log']);
        $this->ran($this->luca, PipelineStatus::Failed);
        $this->assertSame(0, Notice::count());
    }
}
