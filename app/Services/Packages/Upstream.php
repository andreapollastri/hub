<?php

namespace App\Services\Packages;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Every request Hub makes to a public registry goes through here: with a time
 * limit, a size limit, and a check that the address is a public one.
 */
final class Upstream
{
    public const OK = 200;

    public const UNCHANGED = 304;

    public const MISSING = 404;

    /**
     * Get a document.
     *
     * @param  array<string, string>  $headers
     * @return array{status: int, body: string, etag: ?string}
     */
    public function get(string $url, ?string $etag = null, array $headers = []): array
    {
        $response = $this->send('GET', $url, $etag, $headers, ['timeout' => (int) config('hub.packages.timeout')]);

        return ['status' => $this->status($response, $url), 'body' => $response->body(), 'etag' => $response->header('ETag') ?: null];
    }

    /**
     * Get a document or an archive straight into a file, however large it is.
     *
     * @param  array<string, string>  $headers
     * @return array{status: int, etag: ?string}
     */
    public function download(string $url, string $path, ?string $etag = null, array $headers = [], ?int $maxBytes = null): array
    {
        $maxBytes ??= (int) config('hub.packages.max_archive_bytes');
        @mkdir(dirname($path), 0750, true);

        try {
            $response = $this->send('GET', $url, $etag, $headers, [
                'timeout' => (int) config('hub.packages.download_timeout'),
                'sink' => $path,
                'progress' => function ($total, $now) use ($maxBytes, $url) {
                    if (max($total, $now) > $maxBytes) {
                        throw new UpstreamException(sprintf('%s is larger than the %d MB this server accepts.', $url, intdiv($maxBytes, 1024 * 1024)));
                    }
                },
            ]);

            $status = $this->status($response, $url);

            // A faked response (in the tests) never reaches the sink.
            if ($status === self::OK && (! is_file($path) || filesize($path) === 0)) {
                file_put_contents($path, $response->body());
            }

            if ($status === self::OK && filesize($path) > $maxBytes) {
                throw new UpstreamException(sprintf('%s is larger than the %d MB this server accepts.', $url, intdiv($maxBytes, 1024 * 1024)));
            }
        } catch (Throwable $e) {
            @unlink($path);

            throw $e;
        }

        if ($status !== self::OK) {
            @unlink($path);
        }

        return ['status' => $status, 'etag' => $response->header('ETag') ?: null];
    }

    /**
     * Send data and read the JSON that comes back, or null when there is none.
     *
     * @param  array<mixed>  $data
     * @return array<mixed>|null
     */
    public function post(string $url, array $data, bool $asForm = false): ?array
    {
        $this->assertPublic($url);

        try {
            $request = $this->client(['timeout' => (int) config('hub.packages.timeout') * 2]);
            $response = $asForm ? $request->asForm()->post($url, $data) : $request->asJson()->post($url, $data);
        } catch (Throwable $e) {
            throw new UpstreamException($this->host($url).' could not be reached: '.$e->getMessage(), 0, $e);
        }

        if (! $response->successful()) {
            throw new UpstreamException($this->host($url).' answered HTTP '.$response->status().'.');
        }

        $json = $response->json();

        return is_array($json) ? $json : null;
    }

    /**
     * Refuse an address that is not a public one. The address of an archive
     * comes from the metadata of a package, which its author writes: without
     * this check a package could make this server fetch from its own network.
     */
    public function assertPublic(string $url): void
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        if ($host === '' || ! in_array($scheme, ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass'])) {
            throw new UpstreamException('Not an address this server fetches from: '.$url);
        }

        if (in_array($host, $this->knownHosts(), true)) {
            return;
        }

        if ($scheme !== 'https') {
            throw new UpstreamException('Archives are fetched over HTTPS only: '.$url);
        }

        $bare = trim($host, '[]');
        $addresses = filter_var($bare, FILTER_VALIDATE_IP) !== false ? [$bare] : $this->resolve($host);

        // Behind an outgoing proxy the name is resolved by the proxy, not here.
        if ($addresses === [] && (getenv('HTTPS_PROXY') || getenv('https_proxy'))) {
            return;
        }

        if ($addresses === []) {
            throw new UpstreamException('The host of '.$url.' does not resolve.');
        }

        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw new UpstreamException('The host of '.$url.' is not a public address.');
            }
        }
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $options
     */
    private function send(string $method, string $url, ?string $etag, array $headers, array $options): Response
    {
        [$url, $headers] = $this->viaGitHub($url, $headers);
        $this->assertPublic($url);

        if ($etag !== null && $etag !== '') {
            $headers['If-None-Match'] = $etag;
        }

        try {
            return $this->client($options + [
                'allow_redirects' => [
                    'max' => 5,
                    'protocols' => str_starts_with($url, 'http://') ? ['http', 'https'] : ['https'],
                    'on_redirect' => fn ($request, $response, $uri) => $this->assertPublic((string) $uri),
                ],
            ])->replaceHeaders($headers)->send($method, $url);
        } catch (UpstreamException $e) {
            throw $e;
        } catch (Throwable $e) {
            // What a callback threw is further down since Guzzle 8, which wraps it once more.
            for ($cause = $e->getPrevious(); $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof UpstreamException) {
                    throw $cause;
                }
            }

            throw new UpstreamException($this->host($url).' could not be reached: '.$e->getMessage(), 0, $e);
        }
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function client(array $options)
    {
        return Http::withOptions($options + ['connect_timeout' => 10])
            ->withUserAgent((string) config('hub.packages.user_agent'))
            ->accept('application/json');
    }

    private function status(Response $response, string $url): int
    {
        return match (true) {
            $response->status() === 304 => self::UNCHANGED,
            in_array($response->status(), [404, 410], true) => self::MISSING,
            $response->successful() => self::OK,
            default => throw new UpstreamException($this->host($url).' answered HTTP '.$response->status().'.'),
        };
    }

    /**
     * GitHub counts archive requests made through its API against a small
     * hourly allowance. The same archive is served, uncounted, by codeload.
     * With a token, the API is used and the token goes to GitHub alone.
     *
     * @param  array<string, string>  $headers
     * @return array{0: string, 1: array<string, string>}
     */
    private function viaGitHub(string $url, array $headers): array
    {
        if (preg_match('{^https://api\.github\.com/repos/([^/]+)/([^/]+)/zipball/([^/?#]+)$}', $url, $m) !== 1) {
            return [$url, $headers];
        }

        if ($token = config('hub.packages.github_token')) {
            return [$url, $headers + ['Authorization' => 'Bearer '.$token]];
        }

        return ["https://codeload.github.com/{$m[1]}/{$m[2]}/legacy.zip/{$m[3]}", $headers];
    }

    /**
     * @return list<string>
     */
    private function knownHosts(): array
    {
        $hosts = (array) config('hub.packages.known_hosts', []);

        foreach (['composer.upstream', 'composer.advisories', 'composer.malware', 'npm.upstream'] as $key) {
            $hosts[] = strtolower((string) parse_url((string) config('hub.packages.'.$key), PHP_URL_HOST));
        }

        return array_values(array_filter($hosts));
    }

    /**
     * @return list<string>
     */
    private function resolve(string $host): array
    {
        $addresses = @gethostbynamel($host) ?: [];

        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            $addresses[] = $record['ipv6'];
        }

        return $addresses;
    }

    private function host(string $url): string
    {
        return (string) (parse_url($url, PHP_URL_HOST) ?: $url);
    }
}
