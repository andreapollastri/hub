<?php

namespace App\Jobs;

use App\Models\Webhook;
use App\Services\Webhooks\WebhookException;
use App\Services\Webhooks\WebhookTarget;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * The requests of one push to one webhook, each signed with its secret:
 *
 *     X-Hub-Event: push
 *     X-Hub-Delivery: a different id for every request
 *     X-Hub-Signature-256: sha256=<HMAC-SHA256 of the body>
 *
 * When nobody answers, or the other side is broken, a request is made once
 * more and the ones after it are not made: this runs in a process of the web
 * server, which must not wait forever on somebody else's. How the last one
 * went is kept on the webhook, for the people of the project.
 */
class DeliverWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    private const CONNECT_SECONDS = 5;

    private const ANSWER_SECONDS = 10;

    private const RETRY_AFTER_MS = 1000;

    /**
     * @param  list<array<string, mixed>>  $payloads
     */
    public function __construct(
        public readonly int $webhookId,
        public readonly string $event,
        public readonly array $payloads,
        public readonly bool $retry = true,
    ) {}

    public function handle(): void
    {
        $webhook = Webhook::find($this->webhookId);

        if ($webhook === null) {
            return;
        }

        foreach ($this->payloads as $payload) {
            [$status, $error] = $this->deliver($webhook, $payload);

            $webhook->forceFill([
                'last_status' => $status,
                'last_error' => $error === null ? null : mb_strimwidth($error, 0, 250, '…'),
                'last_delivered_at' => now(),
            ])->save();

            if ($error !== null) {
                break;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{0: int|null, 1: string|null} the status, and what went wrong
     */
    private function deliver(Webhook $webhook, array $payload): array
    {
        $body = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        try {
            $response = Http::withHeaders([
                'User-Agent' => 'Hub',
                'X-Hub-Event' => $this->event,
                'X-Hub-Delivery' => (string) Str::uuid(),
                'X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, $webhook->secret),
            ])
                ->withBody($body, 'application/json')
                ->withOptions(['curl' => WebhookTarget::pin($webhook->url)])
                ->withoutRedirecting()
                ->connectTimeout(self::CONNECT_SECONDS)
                ->timeout(self::ANSWER_SECONDS)
                ->retry($this->retry ? 2 : 1, self::RETRY_AFTER_MS, fn (Throwable $e) => $e instanceof ConnectionException
                    || ($e instanceof RequestException && ($e->response->serverError() || $e->response->status() === 429)), false)
                ->post($webhook->url);

            return [$response->status(), $response->successful() ? null : 'It answered '.$response->status().'.'];
        } catch (WebhookException $e) {
            return [null, $e->getMessage()];
        } catch (ConnectionException) {
            return [null, 'It did not answer.'];
        }
    }
}
