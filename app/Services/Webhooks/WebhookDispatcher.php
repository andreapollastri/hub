<?php

namespace App\Services\Webhooks;

use App\Jobs\DeliverWebhook;
use App\Models\Repository;
use App\Models\User;
use App\Models\Webhook;

/**
 * Tells the webhooks of a repository what a push moved.
 *
 * Nobody waits for the requests, and no worker has to run for them all day.
 * After a push over HTTPS they leave from the same process, once the answer
 * is sent. Over SSH a process ends with its answer, so they go in a queue
 * that installer/ssh/run empties as soon as Git has hung up.
 */
final class WebhookDispatcher
{
    /** What Git writes for "nothing": before a new branch, after a deleted one. */
    public const ZERO = '0000000000000000000000000000000000000000';

    public const QUEUE = 'webhooks';

    /** Requests of one push to one webhook at most, for a push of many branches or tags. */
    private const MAX_REFS = 10;

    /**
     * One request for every branch and tag a push created, moved or deleted.
     *
     * @param  array<string, string>  $before  the refs before the push, from GitRepository::refs()
     * @param  array<string, string>  $after  the refs after it
     */
    public function pushed(Repository $repository, ?User $user, array $before, array $after): void
    {
        $moved = array_filter(
            array_unique([...array_keys($after), ...array_keys($before)]),
            fn (string $ref) => ($before[$ref] ?? null) !== ($after[$ref] ?? null),
        );

        if ($moved === []) {
            return;
        }

        foreach ($repository->webhooks()->get() as $webhook) {
            $refs = array_slice(array_filter($moved, fn (string $ref) => $webhook->wants($ref)), 0, self::MAX_REFS);

            if ($refs !== []) {
                $payloads = array_map(
                    fn (string $ref) => $this->push($repository, $user, $ref, $before[$ref] ?? self::ZERO, $after[$ref] ?? self::ZERO),
                    $refs,
                );

                if (request()->route() !== null) {
                    DeliverWebhook::dispatchAfterResponse($webhook->id, 'push', $payloads);
                } else {
                    DeliverWebhook::dispatch($webhook->id, 'push', $payloads)->onQueue(self::QUEUE);
                }
            }
        }
    }

    /** Ask the address whether it is there, now: the test of the page and of the API. */
    public function ping(Webhook $webhook): Webhook
    {
        DeliverWebhook::dispatchSync($webhook->id, 'ping', [['event' => 'ping', 'repository' => self::describe($webhook->repository)]], false);

        return $webhook->refresh();
    }

    /**
     * No email address goes out: a name is enough to say who pushed.
     *
     * @return array<string, mixed>
     */
    private function push(Repository $repository, ?User $user, string $ref, string $before, string $after): array
    {
        $commit = $after === self::ZERO ? null : $repository->git()->lastCommit($after);

        return [
            'event' => 'push',
            'ref' => $ref,
            'before' => $before,
            'after' => $after,
            'created' => $before === self::ZERO,
            'deleted' => $after === self::ZERO,
            'repository' => self::describe($repository),
            'pusher' => $user === null ? null : ['name' => $user->name],
            'head_commit' => $commit === null ? null : [
                'sha' => $commit['sha'],
                'subject' => $commit['subject'],
                'author' => $commit['author_name'],
                'date' => date(DATE_ATOM, $commit['date']),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function describe(Repository $repository): array
    {
        return [
            'full_name' => $repository->fullName(),
            'default_branch' => $repository->default_branch,
            'clone_url' => $repository->cloneUrl(),
            'html_url' => $repository->htmlUrl(),
        ];
    }
}
