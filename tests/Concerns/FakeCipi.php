<?php

namespace Tests\Concerns;

use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A server with Cipi, as its API answers: applications with their releases,
 * and jobs that take a question or two to end.
 */
final class FakeCipi
{
    /** @var array<string, array<string, mixed>> */
    public array $apps = [];

    /** @var array<string, array<string, mixed>> */
    public array $jobs = [];

    /** @var list<string> what was asked, "POST /apps/shop/deploy" */
    public array $asked = [];

    /** @var array<string, string> the HTTP status each application answers with */
    public array $health = [];

    /** @var array<string, bool> what fails: deploy, deploy-late, rollback, artisan, app-create, preview-create, app-edit */
    public array $fails = [];

    /** @var array<string, string> what a kind of job prints, when it goes well */
    public array $prints = [];

    /** @var array<string, mixed>|null */
    public ?array $channel = null;

    /** @var list<string> */
    public array $actors = [];

    public ?int $refuses = null;

    /** Questions a job takes before it is over. */
    public int $pace = 1;

    /**
     * @param  Closure(string $repository, string $branch): ?string  $git  the commit a branch is on, as the server would fetch it
     */
    public function __construct(private readonly string $url, private readonly string $token, private readonly Closure $git) {}

    public static function start(string $url, string $token, Closure $git): self
    {
        $cipi = new self($url, $token, $git);
        Http::fake([$url.'/*' => fn (Request $request) => $cipi->answer($request)]);

        return $cipi;
    }

    /** @param  array<string, mixed>  $more */
    public function app(string $name, string $repository, string $branch = 'main', array $more = []): void
    {
        $this->apps[$name] = $more + ['app' => $name, 'domain' => $name.'.example.com', 'repository' => $repository, 'branch' => $branch, 'php' => '8.4', 'type' => 'laravel', 'suspended' => false, 'env' => [], 'runs' => [], 'releases' => []];
        $this->health[$name] = '200';
    }

    /** Deploy it on the server, without Hub. */
    public function deployByHand(string $name): void
    {
        $this->release($name, 'cli');
    }

    private function answer(Request $request): mixed
    {
        $path = substr((string) parse_url($request->url(), PHP_URL_PATH), strlen('/api'));
        $method = $request->method();
        $this->asked[] = $method.' '.$path;
        $this->actors[] = $request->header('X-Cipi-Actor')[0] ?? '';

        if ($request->header('Authorization')[0] !== 'Bearer '.$this->token) {
            return Http::response(['message' => 'Unauthenticated.'], 401);
        }

        if ($this->refuses !== null) {
            return Http::response(['message' => 'Service Unavailable'], $this->refuses);
        }

        $data = $request->data();

        if ($path === '/status') {
            return Http::response(['data' => ['system' => ['hostname' => 'stg-01', 'cipi' => '6.2.0']]]);
        }

        if ($path === '/notifications/channels/hub') {
            if ($this->channel === null) {
                return Http::response(['error' => "Channel 'hub' not found"], 404);
            }

            $this->channel = $method === 'DELETE' ? null : $data;

            return Http::response(['data' => []]);
        }

        if ($path === '/notifications/channels') {
            $this->channel = $data;

            return Http::response(['data' => []], 201);
        }

        if ($path === '/apps') {
            return $method === 'GET' ? Http::response(['data' => array_values(array_map(self::shown(...), $this->apps))]) : $this->job('app-create', function () use ($data) {
                $this->app($data['user'], $data['repository'], $data['branch'], ['domain' => $data['domain'], 'php' => $data['php'] ?? '8.4']);

                return ['ssh_password' => 'very-secret'];
            });
        }

        if (preg_match('~^/jobs/(\S+)$~', $path, $part) === 1) {
            return $this->jobStatus($part[1]);
        }

        if (preg_match('~^/previews/(\S+)$~', $path, $part) === 1) {
            return isset($this->apps[$part[1]]) ? $this->job('preview-delete', function () use ($part) {
                unset($this->apps[$part[1]]);

                return [];
            }) : Http::response(['error' => 'Not found'], 404);
        }

        [, , $name, $what] = explode('/', $path, 4) + [3 => ''];

        if (! isset($this->apps[$name])) {
            return Http::response(['error' => "App '{$name}' not found"], 404);
        }

        return match ($method.' '.$what) {
            'GET ' => Http::response(['data' => self::shown($this->apps[$name])]),
            'PUT ' => $this->job('app-edit', function () use ($name, $data) {
                $this->apps[$name]['branch'] = $data['branch'];

                return [];
            }),
            'PUT env' => $this->setEnv($name, $data['set']),
            'PUT health' => Http::response(['data' => ['url' => $this->apps[$name]['health_url'] = $data['url']]]),
            'POST health/check' => Http::response(['data' => ['app' => $name, 'got' => $this->health[$name], 'ok' => $this->health[$name] === '200']]),
            'GET deploy/history' => Http::response(['data' => ['app' => $name, 'runs' => array_slice(array_reverse($this->apps[$name]['runs']), 0, (int) ($data['limit'] ?? 30))]]),
            'POST deploy' => $this->job('deploy', fn () => $this->release($name, 'api')),
            'POST deploy/rollback' => $this->job('rollback', fn () => $this->goBack($name)),
            'POST artisan' => $this->job('artisan', fn () => []),
            'GET previews' => Http::response(['data' => ['server_domain' => 'example.com', 'previews' => array_values(array_map(fn (array $app) => ['name' => $app['app'], 'app' => $name, 'branch' => $app['branch'], 'url' => 'https://'.$app['domain']], array_filter($this->apps, fn (array $app) => ($app['preview_of'] ?? null) === $name)))]]),
            'POST previews' => $this->job('preview-create', function () use ($name, $data) {
                $preview = $name.'hubpull'.count($this->apps);
                $this->app($preview, $this->apps[$name]['repository'], $data['branch'], ['preview_of' => $name, 'domain' => $name.'-'.str_replace('/', '-', $data['branch']).'.example.com']);

                return ['preview' => $preview, 'url' => 'https://'.$this->apps[$preview]['domain']];
            }),
            default => Http::response(['message' => 'Not found'], 404),
        };
    }

    /** @param  array<string, mixed>  $app */
    private static function shown(array $app): array
    {
        return array_diff_key($app, ['env' => 0, 'runs' => 0, 'releases' => 0]);
    }

    /** @param  array<string, string>  $values */
    private function setEnv(string $name, array $values): mixed
    {
        $this->apps[$name]['env'] = $values + $this->apps[$name]['env'];

        return Http::response(['data' => ['env' => $this->apps[$name]['env']]]);
    }

    /** @param  Closure(): array<string, mixed>  $do */
    private function job(string $type, Closure $do): mixed
    {
        $id = 'job-'.(count($this->jobs) + 1);
        $this->jobs[$id] = ['type' => $type, 'do' => $do, 'left' => $this->pace, 'status' => 'pending', 'result' => null];

        return Http::response(['job_id' => $id, 'status' => 'pending'], 202);
    }

    private function jobStatus(string $id): mixed
    {
        $job = &$this->jobs[$id];

        if ($job['status'] === 'pending' && $job['left']-- <= 0) {
            $failed = $this->fails[$job['type']] ?? false;
            // One that fails late did its work before
            $job['result'] = $failed ? null : ($job['do'])();

            if (($this->fails['deploy-late'] ?? false) && $job['type'] === 'deploy') {
                $failed = true;
            }

            $job['status'] = $failed ? 'failed' : 'completed';
        }

        return Http::response(['data' => ['id' => $id, 'type' => $job['type'], 'status' => $job['status'], 'exit_code' => $job['status'] === 'pending' ? null : (int) ($job['status'] === 'failed'), 'result' => $job['result'],
            'output' => $job['status'] !== 'failed' && isset($this->prints[$job['type']]) ? $this->prints[$job['type']] : "\e[0;36m→\e[0m {$job['type']} with sk_test_value_of_stripe\n".($job['status'] === 'failed' ? 'It broke' : 'All good')]]);
    }

    /** @return array<string, mixed> */
    private function release(string $name, string $trigger): array
    {
        $app = &$this->apps[$name];
        $commit = ($this->git)($app['repository'], $app['branch']);
        $from = $app['releases'] === [] ? null : (string) array_key_last($app['releases']);
        $number = (string) (count($app['runs']) + 1);
        $app['releases'][$number] = $commit;
        $app['runs'][] = ['result' => 'ok', 'kind' => 'deploy', 'release' => $number, 'from_release' => $from, 'trigger' => $trigger, 'branch' => $app['branch'], 'commit' => $commit, 'finished_at' => now()->toIso8601String()];

        return ['app' => $name, 'deployed' => true];
    }

    /** @return array<string, mixed> */
    private function goBack(string $name): array
    {
        $app = &$this->apps[$name];
        $from = (string) array_key_last($app['releases']);
        array_pop($app['releases']);
        $to = (string) array_key_last($app['releases']);
        $app['runs'][] = ['result' => 'ok', 'kind' => 'rollback', 'release' => $to, 'from_release' => $from, 'trigger' => 'api', 'commit' => $app['releases'][$to], 'finished_at' => now()->toIso8601String()];

        return ['app' => $name, 'rolled_back' => true];
    }

    /** The commit that has the traffic. */
    public function live(string $name): ?string
    {
        return $this->apps[$name]['releases'] === [] ? null : end($this->apps[$name]['releases']);
    }
}
