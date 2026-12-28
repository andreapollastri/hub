<?php

namespace App\Services\Packages\Mirrors;

use App\Enums\Ecosystem;
use App\Models\Package;
use App\Services\Packages\Npm\JsonMembers;
use App\Services\Packages\Npm\Semver;
use App\Services\Packages\Policy;
use App\Services\Packages\PolicyEngine;
use App\Services\Packages\Scan\Rules;
use App\Services\Packages\Scan\Scanner;
use App\Services\Packages\Summary;
use App\Services\Packages\Upstream;
use App\Services\Packages\UpstreamException;
use stdClass;
use Throwable;

/**
 * The mirror of registry.npmjs.org.
 */
final class NpmMirror extends Mirror
{
    /** What a client needs to resolve and install: the rest of a version stays upstream. */
    private const FIELDS = [
        'name', 'version', 'dependencies', 'devDependencies', 'optionalDependencies', 'peerDependencies', 'peerDependenciesMeta',
        'bundleDependencies', 'bundledDependencies', 'acceptDependencies', 'bin', 'directories', 'dist', 'engines', 'os', 'cpu', 'libc',
        'deprecated', 'funding', '_hasShrinkwrap', 'hasInstallScript',
    ];

    /** The document of the public registry, as it came, compressed. */
    private const DOCUMENT = 'packument.json.gz';

    public function ecosystem(): Ecosystem
    {
        return Ecosystem::Npm;
    }

    public static function tarballUrl(string $name, string $version): string
    {
        return url('/npm/'.$name.'/-/'.self::basename($name).'-'.$version.'.tgz');
    }

    /**
     * The name without its scope, as the registry writes it in file names.
     */
    public static function basename(string $name): string
    {
        return str_contains($name, '/') ? explode('/', $name, 2)[1] : $name;
    }

    /**
     * The file a client gets when it asks for a package: only the versions
     * the rules allow, each pointing at this server.
     */
    public function document(Package $package, Policy $policy): string
    {
        $directory = $package->directory();
        $file = $directory.'/client.json';
        $key = sha1(implode('|', [$package->revision, $policy->revision, intdiv(now()->getTimestamp(), 300), url('/'), Scanner::VERSION]));

        if (@file_get_contents($file.'.key') === $key && is_file($file)) {
            return $file;
        }

        $known = $this->versions($package);
        $allowed = array_filter((new PolicyEngine($policy))->verdicts($package, $known), fn ($verdict) => $verdict->isAllowed());
        $pinned = $package->versions()->whereNotNull('archive')->pluck('reference', 'version');
        $temporary = $file.'.'.bin2hex(random_bytes(4));
        $out = fopen($temporary, 'wb') ?: throw new UpstreamException('The document of '.$package->name.' cannot be written.');
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

        fwrite($out, '{"name":'.json_encode($package->name, $flags).',"dist-tags":'.json_encode((object) $this->tags($package, array_map('strval', array_keys($allowed))), $flags).',"versions":{');

        $first = true;
        $time = [];

        foreach (JsonMembers::of('compress.zlib://'.$directory.'/'.self::DOCUMENT, ['versions'], ['versions']) as [, $version, $raw]) {
            if ($version === null || ! isset($allowed[$version]) || ! ($manifest = json_decode($raw)) instanceof stdClass) {
                continue;
            }

            $slim = new stdClass;

            foreach (self::FIELDS as $field) {
                if (property_exists($manifest, $field)) {
                    $slim->{$field} = $manifest->{$field};
                }
            }

            $slim->dist = $slim->dist ?? new stdClass;
            $slim->dist->tarball = self::tarballUrl($package->name, $version);

            // A version Hub stored is served as it was stored, whatever upstream says today.
            if (($stored = $pinned->get($version)) !== null && str_contains($stored, '-') && ($slim->dist->integrity ?? null) !== $stored) {
                $slim->dist->integrity = $stored;
                unset($slim->dist->shasum, $slim->dist->signatures, $slim->dist->attestations);
            }

            if ($known[$version]['scripts']) {
                $slim->hasInstallScript = true;
            }

            fwrite($out, ($first ? '' : ',').json_encode((string) $version, $flags).':'.json_encode($slim, $flags));
            $first = false;

            if ($known[$version]['released'] !== null) {
                $time[$version] = gmdate('Y-m-d\TH:i:s.000\Z', $known[$version]['released']);
            }
        }

        $modified = gmdate('Y-m-d\TH:i:s.000\Z', ($package->changed_at ?? now())->getTimestamp());

        fwrite($out, '},"time":'.json_encode((object) (['modified' => $modified] + $time), $flags).',"modified":"'.$modified.'"}');
        fclose($out);
        rename($temporary, $file);
        Summary::put($file.'.key', $key);

        return $file;
    }

    protected function pull(Package $package): bool
    {
        $directory = $package->directory();
        $document = $directory.'/'.self::DOCUMENT;
        $incoming = $directory.'/incoming-'.bin2hex(random_bytes(4)).'.json';
        $url = rtrim((string) config('hub.packages.npm.upstream'), '/').'/'.str_replace('/', '%2f', $package->name);

        $answer = $this->upstream->download($url, $incoming, is_file($document) ? $package->upstream_etag : null, ['Accept' => 'application/json']);

        if ($answer['status'] === Upstream::MISSING) {
            return false;
        }

        $package->sync_error = null;

        if ($answer['status'] === Upstream::UNCHANGED) {
            return true;
        }

        try {
            [$after, $tags, $description] = $this->summarise($incoming);
        } catch (Throwable $e) {
            @unlink($incoming);

            throw new UpstreamException('The public registry answered something that is not the document of '.$package->name.'.', 0, $e);
        }

        $this->compare($package, $this->versions($package), $after);

        // The documents of npm are mostly repetition: compressed, they take a tenth of the disk.
        $compressed = $incoming.'.gz';
        copy($incoming, 'compress.zlib://'.$compressed);
        unlink($incoming);
        rename($compressed, $document);
        Summary::write($package, $after);

        $package->upstream_etag = $answer['etag'];
        $package->tags = $tags;
        $package->versions_count = count($after);
        $package->latest_version = is_string($tags['latest'] ?? null) ? $tags['latest'] : null;
        $package->description = $description === null ? null : mb_substr($description, 0, 500);
        $package->changed_at = now();
        $package->revision = (int) ($package->revision ?? 1) + 1;

        return true;
    }

    protected function source(Package $package, string $version, array $info, ?string $reference): array
    {
        $url = rtrim((string) config('hub.packages.npm.upstream'), '/').'/'.$package->name.'/-/'.self::basename($package->name).'-'.$version.'.tgz';

        return ['url' => $url, 'extension' => 'tgz', 'integrity' => $reference ?? $info['reference']];
    }

    protected function expectations(Package $package, string $version, array $info): array
    {
        return ['name' => $package->name, 'version' => $version, 'scripts' => $info['scripts']];
    }

    /**
     * Read a document of the public registry without loading it whole.
     *
     * @return array{0: array<string, array{released: ?int, reference: ?string, dev: bool, scripts: bool}>, 1: array<string, string>, 2: ?string}
     */
    private function summarise(string $path): array
    {
        $versions = $tags = $time = [];
        $description = null;

        foreach (JsonMembers::of($path, ['versions'], ['versions', 'dist-tags', 'time', 'description']) as [$key, $version, $raw]) {
            if ($key !== 'versions') {
                $value = json_decode($raw, true);

                match ($key) {
                    'dist-tags' => $tags = is_array($value) ? array_filter($value, 'is_string') : [],
                    'time' => $time = is_array($value) ? $value : [],
                    default => $description = is_string($value) ? $value : null,
                };

                continue;
            }

            $manifest = json_decode($raw, true);

            if ($version === null || ! is_array($manifest) || Semver::parse($version) === null) {
                continue;
            }

            $scripts = is_array($manifest['scripts'] ?? null) ? $manifest['scripts'] : [];
            $integrity = $manifest['dist']['integrity'] ?? $manifest['dist']['shasum'] ?? null;

            $versions[$version] = [
                'released' => null,
                'reference' => is_string($integrity) ? $integrity : null,
                'dev' => false,
                'scripts' => ! empty($manifest['hasInstallScript']) || ! empty($manifest['gypfile']) || array_intersect_key($scripts, array_flip(Rules::INSTALL_HOOKS)) !== [],
            ];
        }

        foreach ($versions as $version => $info) {
            $released = (int) strtotime((string) ($time[$version] ?? ''));
            $versions[$version]['released'] = $released > 0 ? $released : null;
        }

        return [$versions, $tags, $description];
    }

    /**
     * The tags of the package that point at a version this server serves.
     * "latest" moves back to the newest version that is served, so that a
     * plain `npm install` never asks for one that is not.
     *
     * @param  list<string>  $served
     * @return array<string, string>
     */
    private function tags(Package $package, array $served): array
    {
        $tags = array_filter((array) $package->tags, fn ($version) => is_string($version) && in_array($version, $served, true));

        if (! isset($tags['latest']) && $served !== []) {
            $stable = array_values(array_filter($served, [Semver::class, 'isStable'])) ?: $served;
            usort($stable, [Semver::class, 'compare']);
            $tags['latest'] = end($stable);
        }

        return $tags;
    }
}
