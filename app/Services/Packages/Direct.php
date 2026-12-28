<?php

namespace App\Services\Packages;

use App\Services\Packages\Composer\Metadata;
use App\Services\Packages\Mirrors\ComposerMirror;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The packages on the direct list go around the mirror: Hub sends the client
 * to the public registry, stores nothing, and applies no rule.
 */
final class Direct
{
    public function __construct(private readonly Upstream $upstream) {}

    /**
     * Where Composer reads the versions of a package. What it finds there
     * names the code host, so that is where the archive comes from too.
     */
    public function composerDocument(string $name, bool $dev): string
    {
        return rtrim((string) config('hub.packages.composer.upstream'), '/').'/p2/'.$name.($dev ? '~dev' : '').'.json';
    }

    /**
     * The public address of an archive, for the lock files written while the
     * package was mirrored: they name this server.
     */
    public function composerArchive(string $name, string $version, ?string $reference): string
    {
        $dev = str_starts_with($version, 'dev-') || str_ends_with($version, '-dev');

        try {
            $answer = $this->upstream->get($this->composerDocument($name, $dev));
        } catch (UpstreamException $e) {
            throw new Refused(502, "{$name} is a direct package and the public registry cannot be asked: ".$e->getMessage());
        }

        $list = $answer['status'] === Upstream::OK ? (json_decode($answer['body'], true)['packages'][$name] ?? null) : null;
        $url = ComposerMirror::address($name, is_array($list) ? Metadata::expand(array_values($list)) : [], $version, $reference);

        if (! str_starts_with($url, 'https://')) {
            throw new Refused(404, "{$name} {$version} has no archive that can be downloaded over HTTPS.");
        }

        return $url;
    }

    /**
     * The known advisories of these packages, for `composer audit`. An audit
     * that cannot be answered must not stop an install.
     *
     * @param  list<string>  $names
     * @return array<string, array<mixed>>
     */
    public function composerAdvisories(array $names): array
    {
        if ($names === []) {
            return [];
        }

        try {
            $found = $this->upstream->post((string) config('hub.packages.composer.advisories'), ['packages' => $names], asForm: true)['advisories'] ?? [];
        } catch (Throwable) {
            return [];
        }

        return array_filter(is_array($found) ? array_intersect_key($found, array_flip($names)) : [], fn ($list) => is_array($list) && $list !== []);
    }

    /**
     * The document of an npm package as the public registry has it. Only the
     * addresses of the archives change: npm asks the registry it is
     * configured with whatever the document says, and is sent on from here.
     */
    public function npmDocument(string $name, bool $short, ?string $etag): Response
    {
        $upstream = rtrim((string) config('hub.packages.npm.upstream'), '/');
        $type = $short ? 'application/vnd.npm.install-v1+json' : 'application/json';
        $path = (string) tempnam(sys_get_temp_dir(), 'hub-direct-');

        try {
            $answer = $this->upstream->download($upstream.'/'.str_replace('/', '%2f', $name), $path, $etag, ['Accept' => $type]);
        } catch (UpstreamException $e) {
            throw new Refused(502, "{$name} is a direct package and the public registry cannot be asked: ".$e->getMessage());
        }

        $headers = array_filter(['Content-Type' => $type, 'ETag' => $answer['etag'], 'Vary' => 'Accept']);

        if ($answer['status'] === Upstream::UNCHANGED) {
            return new Response('', 304, $headers);
        }

        if ($answer['status'] !== Upstream::OK) {
            throw new Refused(404, "This registry has no package named {$name}.");
        }

        $document = fopen($path, 'rb');
        // The open file stays readable until it is closed, and nothing is left behind if the client goes away.
        unlink($path);

        return new StreamedResponse(fn () => $this->rewrite($document, $upstream.'/', url('/npm').'/'), 200, $headers);
    }

    public function npmArchive(string $name, string $file): string
    {
        return rtrim((string) config('hub.packages.npm.upstream'), '/').'/'.$name.'/-/'.rawurlencode($file);
    }

    /**
     * Print a document with the archives at another address, a piece at a time:
     * some documents of npm are larger than the memory of a request.
     *
     * @param  resource  $document
     */
    private function rewrite($document, string $from, string $to): void
    {
        // JSON may write a slash as it is, or with a backslash before it.
        $texts = fn (string $address): array => ['"tarball":"'.$address, '"tarball":"'.str_replace('/', '\\/', $address)];
        [$from, $to] = [$texts($from), $texts($to)];
        $keep = strlen($from[1]) - 1;
        $rest = '';

        while (! feof($document)) {
            $rest = str_replace($from, $to, $rest.fread($document, 1 << 20));

            // The end of this piece may be the beginning of the text that is looked for.
            if (strlen($rest) > $keep) {
                echo substr($rest, 0, -$keep);
                $rest = substr($rest, -$keep);
            }
        }

        echo $rest;
        fclose($document);
    }
}
