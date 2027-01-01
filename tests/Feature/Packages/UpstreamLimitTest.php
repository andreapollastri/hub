<?php

namespace Tests\Feature\Packages;

use App\Services\Packages\Upstream;
use App\Services\Packages\UpstreamException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The limits of a download against a small server, without a fake: a fake
 * never calls back while the bytes arrive.
 */
class UpstreamLimitTest extends TestCase
{
    private string $directory;

    private Process $server;

    private int $port;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/hub-upstream-'.bin2hex(random_bytes(8));
        mkdir($this->directory);
        file_put_contents($this->directory.'/index.php', <<<'PHP'
            <?php
            if ($_SERVER['REQUEST_URI'] === '/away') { header('Location: http://127.0.0.2/secret', true, 302); exit; }
            if ($_SERVER['REQUEST_URI'] === '/endless') { while (true) { echo str_repeat('x', 65536); flush(); } }
            echo 'the archive';
            PHP);

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        $this->server = new Process([PHP_BINARY, '-S', '127.0.0.1:'.$this->port, $this->directory.'/index.php'], $this->directory);
        $this->server->start();

        for ($try = 0; $try < 50 && ! @fsockopen('127.0.0.1', $this->port); $try++) {
            usleep(100_000);
        }

        config(['hub.packages.download_timeout' => 10, 'hub.packages.composer.upstream' => 'http://127.0.0.1:'.$this->port]);
    }

    protected function tearDown(): void
    {
        $this->server->stop(0);
        array_map(unlink(...), glob($this->directory.'/*') ?: []);
        rmdir($this->directory);

        parent::tearDown();
    }

    public function test_a_download_past_the_limit_is_refused_and_leaves_no_file(): void
    {
        $path = $this->directory.'/archive.zip';

        $this->assertSame(Upstream::OK, app(Upstream::class)->download($this->url('/archive'), $path, maxBytes: 1024 * 1024)['status']);
        $this->assertStringEqualsFile($path, 'the archive');

        try {
            app(Upstream::class)->download($this->url('/endless'), $path, maxBytes: 1024 * 1024);
            $this->fail('A file past the limit was accepted.');
        } catch (UpstreamException $e) {
            $this->assertStringContainsString('is larger than the 1 MB this server accepts', $e->getMessage());
        }

        $this->assertFileDoesNotExist($path);
    }

    public function test_a_redirect_to_an_address_that_is_not_public_is_not_followed(): void
    {
        $this->expectException(UpstreamException::class);
        $this->expectExceptionMessage('Archives are fetched over HTTPS only');

        app(Upstream::class)->download($this->url('/away'), $this->directory.'/archive.zip');
    }

    private function url(string $path): string
    {
        return 'http://127.0.0.1:'.$this->port.$path;
    }
}
