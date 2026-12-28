<?php

namespace App\Jobs;

use App\Models\Repository;
use App\Services\Webhooks\WebhookSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One event for the webhooks of a repository, sent by the worker.
 */
class SendWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /**
     * @param  array<string, mixed>  $payload
     * @param  string|null  $branch  the branch it is about: a webhook may want one only
     */
    public function __construct(
        public readonly int $repositoryId,
        public readonly string $event,
        public readonly array $payload,
        public readonly ?string $branch,
    ) {
        $this->onQueue(CallWebhooks::QUEUE);
    }

    public function handle(WebhookSender $webhooks): void
    {
        $repository = Repository::find($this->repositoryId);

        if ($repository !== null) {
            $webhooks->send($repository, $this->event, $this->payload, $this->branch);
        }
    }
}
