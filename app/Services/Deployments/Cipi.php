<?php

namespace App\Services\Deployments;

use App\Models\Server;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * The API of Cipi on one server: only the calls Hub needs.
 *
 * What takes time there is a job: the call answers with its id, and job()
 * says how it goes.
 */
final class Cipi
{
    /** What the token of Hub has to open, as "cipi api token create" calls them. */
    public const ABILITIES = ['status-view', 'apps-view', 'apps-create', 'apps-edit', 'apps-delete', 'apps-env', 'apps-artisan', 'deploy-manage', 'health-view', 'health-manage', 'notifications-manage'];

    private const CHANNEL = 'hub';

    public function __construct(private readonly Server $server, private readonly ?User $by = null) {}

    /**
     * The server itself.
     *
     * @return array<string, mixed>
     */
    public function status(): array
    {
        return $this->call('GET', '/status');
    }

    /**
     * Every application of the server.
     *
     * @return list<array<string, mixed>>
     */
    public function apps(): array
    {
        return array_values(array_filter($this->call('GET', '/apps'), is_array(...)));
    }

    /** @return array<string, mixed>|null  null when the server has no application of this name */
    public function app(string $app): ?array
    {
        return $this->orNull(fn () => $this->call('GET', '/apps/'.rawurlencode($app)));
    }

    /** @param  array<string, mixed>  $settings */
    public function createApp(array $settings): string
    {
        return $this->job('POST', '/apps', $settings);
    }

    /** The branch the next deploys take. Null when it was that one already. */
    public function setBranch(string $app, string $branch): ?string
    {
        return $this->send('PUT', '/apps/'.rawurlencode($app), ['branch' => $branch])->json('job_id');
    }

    /**
     * Written over what the .env has. The answer holds every value of it, so
     * it is not looked at.
     *
     * @param  array<string, string>  $values
     */
    public function setEnv(string $app, array $values): void
    {
        $this->send('PUT', '/apps/'.rawurlencode($app).'/env', ['set' => $values]);
    }

    public function deploy(string $app): string
    {
        return $this->job('POST', '/apps/'.rawurlencode($app).'/deploy');
    }

    public function rollback(string $app): string
    {
        return $this->job('POST', '/apps/'.rawurlencode($app).'/deploy/rollback');
    }

    public function artisan(string $app, string $command): string
    {
        return $this->job('POST', '/apps/'.rawurlencode($app).'/artisan', ['command' => $command]);
    }

    /**
     * The last releases, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function releases(string $app, int $limit = 5): array
    {
        return array_values(array_filter($this->call('GET', '/apps/'.rawurlencode($app).'/deploy/history', ['limit' => $limit])['runs'] ?? [], is_array(...)));
    }

    public function setHealth(string $app, string $url): void
    {
        $this->send('PUT', '/apps/'.rawurlencode($app).'/health', ['url' => $url, 'expect' => 200]);
    }

    /**
     * Ask the application whether it answers, now.
     *
     * @return array{ok: bool, got: string}
     */
    public function health(string $app): array
    {
        $answer = $this->call('POST', '/apps/'.rawurlencode($app).'/health/check');

        return ['ok' => (bool) ($answer['ok'] ?? false), 'got' => (string) ($answer['got'] ?? '')];
    }

    /** @return array{status: string, output: string, result: array<string, mixed>, exit: ?int} */
    public function jobStatus(string $id): array
    {
        $job = $this->call('GET', '/jobs/'.rawurlencode($id));

        return [
            'status' => (string) ($job['status'] ?? 'failed'),
            'output' => is_string($job['output'] ?? null) ? $job['output'] : '',
            'result' => is_array($job['result'] ?? null) ? $job['result'] : [],
            'exit' => isset($job['exit_code']) ? (int) $job['exit_code'] : null,
        ];
    }

    /** An application like this one, on another branch, under the domain of the server. */
    public function createPreview(string $app, string $branch, ?string $database): string
    {
        // Kept: Hub removes it when the pull request closes, whatever happens to the branch.
        // Without a deploy: that comes after its .env, as for every other application.
        return $this->job('POST', '/apps/'.rawurlencode($app).'/previews', array_filter(['branch' => $branch, 'db' => $database, 'keep' => true, 'deploy' => false], fn ($value) => $value !== null));
    }

    /**
     * @return array{app: string, url: string}|null
     */
    public function previewOf(string $app, string $branch): ?array
    {
        $previews = $this->orNull(fn () => $this->call('GET', '/apps/'.rawurlencode($app).'/previews')) ?? [];
        $preview = collect($previews['previews'] ?? [])->first(fn ($preview) => is_array($preview) && ($preview['branch'] ?? null) === $branch);

        return $preview === null ? null : ['app' => (string) ($preview['name'] ?? ''), 'url' => (string) ($preview['url'] ?? '')];
    }

    public function deletePreview(string $app): ?string
    {
        return $this->orNull(fn () => $this->job('DELETE', '/previews/'.rawurlencode($app)));
    }

    /** Ask the server to say when something it deploys changes, signed with a secret only the two of us have. */
    public function listen(string $url, string $secret): void
    {
        $channel = ['url' => $url, 'secret' => $secret, 'events' => ['deploy_success', 'deploy_fail', 'deploy_rollback', 'deploy_health_fail'], 'enabled' => true];

        try {
            $this->send('PUT', '/notifications/channels/'.self::CHANNEL, $channel);
        } catch (CipiException $e) {
            if ($e->status !== 404) {
                throw $e;
            }

            $this->send('POST', '/notifications/channels', ['type' => 'webhook', 'id' => self::CHANNEL] + $channel);
        }
    }

    public function stopListening(): void
    {
        $this->orNull(fn () => $this->send('DELETE', '/notifications/channels/'.self::CHANNEL)->json());
    }

    /** @param  array<string, mixed>  $data */
    private function job(string $method, string $path, array $data = []): string
    {
        $id = $this->send($method, $path, $data)->json('job_id');

        return is_string($id) && $id !== '' ? $id : throw new CipiException('The server did not say which job does it. Is this the API of Cipi?', 500);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<mixed>
     */
    private function call(string $method, string $path, array $data = []): array
    {
        $answer = $this->send($method, $path, $data)->json('data');

        return is_array($answer) ? $answer : throw new CipiException('The answer is not the one of the API of Cipi. Is the address right?', 500);
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $ask
     * @return T|null
     */
    private function orNull(\Closure $ask): mixed
    {
        try {
            return $ask();
        } catch (CipiException $e) {
            return $e->status === 404 ? null : throw $e;
        }
    }

    /** @param  array<string, mixed>  $data */
    private function send(string $method, string $path, array $data = []): Response
    {
        $request = Http::baseUrl(rtrim($this->server->url, '/').'/api')
            ->withToken($this->server->token)
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(30)
            // The token goes to the address an administrator wrote, and nowhere that address sends to
            ->withOptions(['allow_redirects' => false])
            ->withUserAgent('Hub/'.trim((string) @file_get_contents(base_path('VERSION'))));

        if ($this->by !== null) {
            // The log of Cipi then says who, and not only that it was Hub
            $request->withHeader('X-Cipi-Actor', Str::limit(trim((string) preg_replace('/[^\x20-\x7e]/', '', Str::ascii($this->by->name))).' (Hub)', 180, ''));
        }

        try {
            $response = $request->send($method, $path, $method === 'GET' ? ['query' => $data] : ['json' => $data === [] ? new \stdClass : $data]);
        } catch (ConnectionException $e) {
            throw new CipiException('The server does not answer: '.Str::limit(Str::squish(Str::before($e->getMessage(), ' (see')), 200));
        }

        if ($response->successful()) {
            return $response;
        }

        $why = $response->json('error') ?? $response->json('message');
        $why = is_string($why) ? Str::limit(Str::squish($why), 300) : null;

        throw new CipiException(match (true) {
            $response->status() === 401 => 'The server does not accept the token of Hub. Make a new one there and give it to Hub.',
            $response->status() === 403 => 'The token of Hub is not allowed to do this on the server'.($why === null ? '' : ' ('.$why.')').'.',
            $response->redirect() => 'The server sends to another address. Write the address of the API as it is.',
            $why !== null => $why,
            default => 'The server answered HTTP '.$response->status().'.',
        }, $response->status());
    }
}
