<?php

namespace App\Services\Notices;

use App\Enums\NoticeTopic;
use App\Models\Notice;
use App\Models\Project;
use App\Models\User;
use App\Notifications\News;
use App\Support\Mail;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Email about what happens in the projects, to the people who want to hear
 * of it and are still there when it leaves.
 *
 * What is written down here is sent by the worker, every minute. Things about
 * the same pull request wait a little for each other: five comments in a row
 * are one email.
 */
final class Notices
{
    /** Seconds of quiet before an email about a conversation leaves. */
    public const QUIET = 90;

    /** And the most it waits, however lively the conversation is. */
    private const LONGEST = 600;

    /** After this many hours an email that could not be sent is old news. */
    private const STALE = 24;

    /**
     * @param  iterable<User|null>  $people
     * @param  string  $about  what the email is about, such as "pull:12"
     * @param  array{subject: string, title: string, url: string, button: string, line: string, where?: string|null, quote?: string|null}  $item
     * @param  User|null  $by  who did it, and knows already
     */
    public function tell(iterable $people, NoticeTopic $topic, Project $project, string $about, array $item, ?User $by = null, int $quiet = 0): void
    {
        if (! Mail::works()) {
            return;
        }

        collect($people)->filter()->unique('id')
            ->reject(fn (User $user) => $user->id === $by?->id || $user->isSuspended() || ! $user->hearsOf($topic, $project))
            ->each(fn (User $user) => Notice::create([
                'user_id' => $user->id, 'project_id' => $project->id, 'topic' => $topic, 'about' => $about, 'item' => $item,
                'ready_at' => now()->addSeconds($quiet), 'created_at' => now(),
            ]));
    }

    /** Send what is ready. Says how many emails left. */
    public function send(): int
    {
        Notice::where('created_at', '<', now()->subHours(self::STALE))->delete();

        $ready = Notice::selectRaw('user_id, about, max(ready_at) as last, min(created_at) as first')->groupBy('user_id', 'about')->toBase()->get()
            ->filter(fn (object $group) => $group->last <= now()->toDateTimeString() || $group->first <= now()->subSeconds(self::LONGEST)->toDateTimeString());
        $sent = 0;

        foreach ($ready as $group) {
            $notices = Notice::where('user_id', $group->user_id)->where('about', $group->about)->with(['user', 'project'])->orderBy('id')->get();

            try {
                $sent += (int) $this->write($notices);
            } catch (Throwable $e) {
                // The mail server does not answer: the rest would wait for it too. In a minute there is another try.
                Log::warning('an email could not be sent', ['message' => $e->getMessage()]);

                break;
            }

            Notice::whereKey($notices->modelKeys())->delete();
        }

        return $sent;
    }

    /**
     * @param  Collection<int, Notice>  $notices
     */
    private function write(Collection $notices): bool
    {
        [$user, $project] = [$notices[0]->user, $notices[0]->project];

        // Somebody who left the project meanwhile does not read what happens in it
        $notices = $notices->filter(fn (Notice $notice) => $notice->topic === NoticeTopic::Membership || $project->roleOf($user) !== null)->values();

        if ($notices->isEmpty() || $user->isSuspended()) {
            return false;
        }

        $user->notifyNow(new News($notices->last()->about, $notices->last()->topic, $notices->pluck('item')->all()));

        return true;
    }
}
