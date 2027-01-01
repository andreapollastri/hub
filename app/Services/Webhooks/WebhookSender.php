<?php

namespace App\Services\Webhooks;

use App\Enums\PullRequestStatus;
use App\Jobs\CallWebhooks;
use App\Jobs\SendWebhook;
use App\Models\Deployment;
use App\Models\PipelineRun;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Models\User;
use App\Models\Webhook;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Calls the webhooks of a repository when a branch or a tag moves, and when
 * something happens to its pipelines and pull requests.
 *
 * The events look like GitHub's, headers and signature included, because the
 * tools that receive webhooks already know those: Cipi, a deploy script, a chat.
 */
class WebhookSender
{
    /** What Git writes for a branch that is not there. */
    private const NOTHING = '0000000000000000000000000000000000000000';

    private const MAX_ANSWER_BYTES = 256 * 1024;

    public function __construct(private readonly WebhookAddress $address) {}

    /**
     * Deliver a push once the answer to it has left: nobody waits for
     * somebody else's server with their terminal open.
     *
     * @param  array<string, string>  $before  the refs before the push, from GitRepository::refs()
     * @param  array<string, string>  $after  the refs after it
     */
    public function pushedAfterResponse(Repository $repository, ?User $user, array $before, array $after): void
    {
        if (! $repository->webhooks()->exists()) {
            return;
        }

        // Over SSH the process ends with its answer. The calls wait in a queue that
        // installer/ssh/run empties as soon as Git has hung up.
        if (request()->route() === null) {
            CallWebhooks::dispatch($repository->id, $user?->id, array_diff_assoc($before, $after), array_diff_assoc($after, $before));

            return;
        }

        app()->terminating(function () use ($repository, $user, $before, $after) {
            // PHP-FPM has closed the connection by now. Without this a client that hangs up would stop the calls.
            ignore_user_abort(true);
            rescue(fn () => $this->pushed($repository, $user, $before, $after));
        });
    }

    /**
     * One event for every branch and tag a push created, moved or deleted.
     *
     * @param  array<string, string>  $before
     * @param  array<string, string>  $after
     */
    public function pushed(Repository $repository, ?User $user, array $before, array $after): void
    {
        $webhooks = $repository->webhooks()->get();

        if ($webhooks->isEmpty()) {
            return;
        }

        $refs = array_filter(array_unique([...array_keys($after), ...array_keys($before)]), fn (string $ref) => ($before[$ref] ?? null) !== ($after[$ref] ?? null));

        $refs = array_filter($refs, fn (string $ref) => $webhooks->contains(fn (Webhook $webhook) => $webhook->wants($ref)));

        foreach (array_slice($refs, 0, (int) config('hub.webhooks.max_refs_per_push', 10)) as $ref) {
            $this->deliver($webhooks->filter(fn (Webhook $webhook) => $webhook->wants($ref)), 'push', $this->push($repository, $user, $ref, $before[$ref] ?? null, $after[$ref] ?? null));
        }
    }

    /** @param  'started'|'finished'  $action */
    public function pipeline(PipelineRun $run, string $action): void
    {
        $repository = $run->repository;
        $branch = $run->ref_type === 'branch' ? $run->ref : null;

        $this->later($repository, 'pipeline', $branch, fn () => [
            'action' => $action,
            'pipeline' => [
                'number' => $run->number,
                'status' => $run->status->value,
                'trigger' => $run->trigger,
                'ref' => $run->ref,
                'ref_type' => $run->ref_type,
                'commit' => $run->commit_sha,
                'subject' => $run->commit_subject,
                'duration' => $run->duration(),
                'error' => $run->error,
                'html_url' => $repository->htmlUrl().'/pipelines/'.$run->number,
            ],
            'repository' => $this->repository($repository),
            'sender' => ['name' => $run->user->name ?? 'Hub'],
        ]);
    }

    /** @param  'waiting'|'started'|'finished'  $action */
    public function deployment(Deployment $deployment, string $action): void
    {
        $repository = $deployment->repository;
        $pull = $deployment->pullRequest;

        $this->later($repository, 'deployment', $pull->source ?? $deployment->ref, fn () => [
            'action' => $action,
            'deployment' => [
                'number' => $deployment->number,
                'kind' => $deployment->kind->value,
                'status' => $deployment->status->value,
                'environment' => $deployment->environment->name,
                'pull_request' => $pull?->number,
                'commit' => $deployment->commit_sha,
                'subject' => $deployment->commit_subject,
                'release' => $deployment->release,
                'url' => $deployment->url,
                'duration' => $deployment->duration(),
                'error' => $deployment->error,
                'html_url' => $deployment->url(),
            ],
            'repository' => $this->repository($repository),
            'sender' => ['name' => $deployment->user->name ?? 'Hub'],
        ]);
    }

    /** @param  array<string, mixed>  $details */
    public function pullRequest(PullRequest $pull, string $action, ?User $by, array $details): void
    {
        $this->later($pull->repository, 'pull_request', $pull->target, fn () => [
            'action' => $action,
            'number' => $pull->number,
            'pull_request' => [
                'number' => $pull->number,
                'title' => $pull->title,
                'state' => $pull->isOpen() ? 'open' : 'closed',
                'merged' => $pull->status === PullRequestStatus::Merged,
                'draft' => $pull->draft,
                'user' => ['name' => $pull->author->name ?? 'Hub'],
                'head' => ['ref' => $pull->source, 'sha' => $pull->head_sha],
                'base' => ['ref' => $pull->target, 'sha' => $pull->base_sha],
                'merge_commit_sha' => $pull->merge_sha,
                'html_url' => $pull->url(),
            ],
            ...($action === 'reviewed' ? ['review' => ['state' => $details['verdict'] ?? null]] : []),
            'repository' => $this->repository($pull->repository),
            'sender' => ['name' => $by->name ?? 'Hub'],
        ]);
    }

    /**
     * The worker calls: whoever pressed a button, or runs a pipeline, does
     * not wait for somebody else's server.
     *
     * @param  \Closure(): array<string, mixed>  $payload
     */
    private function later(Repository $repository, string $event, ?string $branch, \Closure $payload): void
    {
        if ($repository->webhooks()->get()->contains(fn (Webhook $webhook) => $webhook->hears($event, $branch))) {
            SendWebhook::dispatch($repository->id, $event, $payload(), $branch);
        }
    }

    /** @param  array<string, mixed>  $payload */
    public function send(Repository $repository, string $event, array $payload, ?string $branch): void
    {
        $webhooks = $repository->webhooks()->get()->filter(fn (Webhook $webhook) => $webhook->hears($event, $branch));

        if ($webhooks->isNotEmpty()) {
            $this->deliver($webhooks, $event, $payload);
        }
    }

    /**
     * Ask a webhook whether it is there, without anything having happened.
     */
    public function ping(Webhook $webhook): void
    {
        $this->deliver(collect([$webhook]), 'ping', ['zen' => 'Your code stays on your server.', 'hook_id' => $webhook->id, 'repository' => $this->repository($webhook->repository)]);
    }

    /**
     * Send one event to every webhook at the same time, and keep how it went.
     *
     * @param  Collection<int, Webhook>  $webhooks
     * @param  array<string, mixed>  $payload
     */
    private function deliver(Collection $webhooks, string $event, array $payload): void
    {
        $body = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $targets = [];
        $outcomes = [];

        foreach ($webhooks as $webhook) {
            try {
                $targets[$webhook->id] = $this->address->resolve($webhook->url);
            } catch (WebhookException $e) {
                $outcomes[$webhook->id] = $e;
            }
        }

        // Guzzle 8 wraps what a callback throws, and Laravel gives the answer so far as if it were whole.
        $cut = collect();

        $outcomes += Http::pool(fn (Pool $pool) => $webhooks->filter(fn (Webhook $webhook) => isset($targets[$webhook->id]))->map(
            fn (Webhook $webhook) => $pool->as((string) $webhook->id)
                ->withHeaders($this->headers($event, $body, $webhook->secret))
                ->withOptions($this->options($targets[$webhook->id], function (WebhookException $e) use ($cut, $webhook): void {
                    $cut->put($webhook->id, $e);
                }))
                ->withBody($body, 'application/json')
                ->post($webhook->url)
        )->all());

        foreach ($webhooks as $webhook) {
            $outcome = $cut->get($webhook->id) ?? $outcomes[$webhook->id] ?? null;

            // A webhook deleted in the meantime is not brought back: this is an update, never an insert.
            Webhook::whereKey($webhook->id)->update([
                'delivered_at' => now(),
                'status' => $outcome instanceof Response ? $outcome->status() : null,
                'error' => $outcome instanceof Response ? null : self::reason($outcome),
            ]);
        }
    }

    /**
     * @return array<string, string>
     */
    private function headers(string $event, string $body, string $secret): array
    {
        $id = (string) Str::uuid();

        return [
            'User-Agent' => 'Hub-Webhook',
            'X-Hub-Event' => $event,
            'X-Hub-Delivery' => $id,
            'X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, $secret),
            'X-GitHub-Event' => $event,
            'X-GitHub-Delivery' => $id,
        ];
    }

    /**
     * @param  array{host: string, port: int, addresses: list<string>}  $target
     * @param  callable(WebhookException): void  $cut
     * @return array<string, mixed>
     */
    private function options(array $target, callable $cut): array
    {
        $addresses = array_map(fn (string $address) => str_contains($address, ':') ? '['.$address.']' : $address, $target['addresses']);

        return [
            // A redirect could lead where the check would have refused to go.
            'allow_redirects' => false,
            'connect_timeout' => 5,
            'timeout' => (int) config('hub.webhooks.timeout', 10),
            'http_errors' => false,
            'curl' => [
                CURLOPT_RESOLVE => [$target['host'].':'.$target['port'].':'.implode(',', $addresses)],
            ],
            // Only the status of the answer counts. One that never ends must not fill the memory.
            'progress' => function (int $size, int $received) use ($cut) {
                if ($received > self::MAX_ANSWER_BYTES) {
                    $cut($e = new WebhookException('The answer was too long.'));

                    throw $e;
                }
            },
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function push(Repository $repository, ?User $user, string $ref, ?string $before, ?string $after): array
    {
        $commit = $after === null ? null : $repository->git()->lastCommit($after);

        return [
            'ref' => $ref,
            'before' => $before ?? self::NOTHING,
            'after' => $after ?? self::NOTHING,
            'created' => $before === null,
            'deleted' => $after === null,
            'repository' => $this->repository($repository),
            // Names, not addresses: a webhook leaves the server, and an email is not needed to deploy.
            'pusher' => ['name' => $user->name ?? 'Hub'],
            'head_commit' => $commit === null ? null : [
                'id' => $after,
                'message' => $commit['subject'],
                'timestamp' => gmdate('Y-m-d\TH:i:s\Z', (int) $commit['date']),
                'url' => url('/projects/'.$repository->project->slug.'/'.$repository->slug.'/tree/'.$after),
                'author' => ['name' => $commit['author_name']],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function repository(Repository $repository): array
    {
        return [
            'id' => $repository->id,
            'name' => $repository->slug,
            'full_name' => $repository->fullName(),
            'private' => true,
            'default_branch' => $repository->default_branch,
            'html_url' => url('/projects/'.$repository->fullName()),
            'clone_url' => $repository->cloneUrl(),
        ];
    }

    /**
     * Why a call did not get an answer, in words. What curl says is not for
     * the page: it names addresses of the server.
     */
    private static function reason(mixed $outcome): string
    {
        for ($cause = $outcome; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
            if ($cause instanceof WebhookException) {
                return $cause->getMessage();
            }
        }

        $message = $outcome instanceof Throwable ? $outcome->getMessage() : '';

        return match (true) {
            preg_match('/cURL error 28\b/', $message) === 1 => 'No answer in time.',
            preg_match('/cURL error (35|51|58|60|77|83|90)\b/', $message) === 1 => 'The certificate of the address was not accepted.',
            preg_match('/cURL error 7\b/', $message) === 1 => 'Nothing answers at this address.',
            default => 'The call failed.',
        };
    }
}
