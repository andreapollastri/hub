<?php

namespace App\Jobs;

use App\Models\Repository;
use App\Models\User;
use App\Services\Webhooks\WebhookSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The webhooks of a push that came over SSH, once Git has hung up.
 */
class CallWebhooks implements ShouldQueue
{
    use Queueable;

    public const QUEUE = 'webhooks';

    public int $tries = 1;

    /**
     * @param  array<string, string>  $before  the refs that moved, as they were
     * @param  array<string, string>  $after  the refs that moved, as they are
     */
    public function __construct(
        public readonly int $repositoryId,
        public readonly ?int $userId,
        public readonly array $before,
        public readonly array $after,
    ) {
        $this->onQueue(self::QUEUE);
    }

    public function handle(WebhookSender $webhooks): void
    {
        $repository = Repository::find($this->repositoryId);

        if ($repository !== null) {
            $webhooks->pushed($repository, User::find($this->userId), $this->before, $this->after);
        }
    }
}
