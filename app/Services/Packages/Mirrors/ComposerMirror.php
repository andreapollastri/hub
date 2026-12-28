<?php

namespace App\Services\Packages\Mirrors;

use App\Enums\Ecosystem;
use App\Models\Package;
use App\Services\Packages\Composer\Metadata;
use App\Services\Packages\Policy;
use App\Services\Packages\PolicyEngine;
use App\Services\Packages\Refused;
use App\Services\Packages\Scan\Scanner;
use App\Services\Packages\Summary;
use App\Services\Packages\Upstream;
use App\Services\Packages\UpstreamException;
use Composer\Semver\Comparator;
use Composer\Semver\VersionParser;
use Throwable;

/**
 * The mirror of packagist.org.
 */
final class ComposerMirror extends Mirror
{
    public function ecosystem(): Ecosystem
    {
        return Ecosystem::Composer;
    }

    /**
     * The address a client downloads a version from. The commit is part of
     * it, so a lock file keeps naming exactly what was installed.
     */
    public static function distUrl(string $name, string $version, ?string $reference): string
    {
        $reference = preg_match('/^[A-Za-z0-9._-]{1,100}$/', (string) $reference) === 1 ? $reference : '-';

        return url('/composer/dist/'.$name.'/'.$reference.'/'.implode('/', array_map('rawurlencode', explode('/', $version))).'.zip');
    }

    /**
     * What Composer gets when it asks for the versions of a package: only
     * the versions the rules allow, each pointing at this server.
     */
    public function document(Package $package, bool $dev, Policy $policy): string
    {
        $file = $package->directory().'/client-'.($dev ? 'dev' : 'stable').'.json';
        $key = sha1(implode('|', [$package->revision, $policy->revision, intdiv(now()->getTimestamp(), 300), url('/'), Scanner::VERSION]));

        if (@file_get_contents($file.'.key') === $key && is_file($file)) {
            return (string) file_get_contents($file);
        }

        $entries = $this->entries($package, $dev);
        $known = $this->versions($package);
        $asked = [];

        foreach ($entries as $entry) {
            if (isset($known[$entry['version'] ?? ''])) {
                $asked[$entry['version']] = $known[$entry['version']];
            }
        }

        $verdicts = (new PolicyEngine($policy))->verdicts($package, $asked);
        $pinned = $package->versions()->whereNotNull('archive')->pluck('reference', 'version');
        $served = [];

        foreach ($entries as $entry) {
            $version = $entry['version'] ?? null;

            if (! is_string($version) || ! isset($verdicts[$version]) || ! $verdicts[$version]->isAllowed() || ($entry['dist']['type'] ?? null) !== 'zip') {
                continue;
            }

            $reference = ! $asked[$version]['dev'] && $pinned->get($version) !== null ? $pinned->get($version) : $asked[$version]['reference'];

            // Whatever the public registry wrote there, this is a version of the package that was asked for.
            $entry['name'] = $package->name;
            $entry['dist'] = ['type' => 'zip', 'url' => self::distUrl($package->name, $version, $reference), 'reference' => (string) $reference, 'shasum' => ''];

            // With the source left in, Composer would clone from the public
            // host whenever this server refuses an archive.
            unset($entry['source'], $entry['notification-url']);

            $served[] = $entry;
        }

        $json = (string) json_encode(['minified' => 'composer/2.0', 'packages' => [$package->name => Metadata::minify($served)]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        Summary::put($file, $json);
        Summary::put($file.'.key', $key);

        return $json;
    }

    protected function pull(Package $package): bool
    {
        $base = rtrim((string) config('hub.packages.composer.upstream'), '/').'/p2/'.$package->name;
        $directory = $package->directory();
        $have = is_file($directory.'/stable.json') && is_file($directory.'/dev.json');
        $etags = $have ? array_pad(explode("\n", (string) $package->upstream_etag), 2, '') : ['', ''];

        $answers = [
            'stable' => $this->upstream->get($base.'.json', $etags[0]),
            'dev' => $this->upstream->get($base.'~dev.json', $etags[1]),
        ];

        if ($answers['stable']['status'] === Upstream::MISSING && $answers['dev']['status'] === Upstream::MISSING) {
            return false;
        }

        $changed = ! $have;

        foreach ($answers as $kind => $answer) {
            if ($answer['status'] === Upstream::UNCHANGED) {
                continue;
            }

            $versions = [];

            if ($answer['status'] === Upstream::OK) {
                $list = json_decode($answer['body'], true)['packages'][$package->name] ?? null;

                if (! is_array($list)) {
                    throw new UpstreamException('The public registry answered something that is not the metadata of '.$package->name.'.');
                }

                $versions = Metadata::expand(array_values($list));
            }

            Summary::put($directory.'/'.$kind.'.json', (string) json_encode($versions, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $changed = true;
        }

        if ($changed) {
            $this->summarise($package);
        }

        $package->upstream_etag = ($answers['stable']['etag'] ?? $etags[0])."\n".($answers['dev']['etag'] ?? $etags[1]);
        $package->sync_error = null;

        return true;
    }

    protected function source(Package $package, string $version, array $info, ?string $reference): array
    {
        return ['url' => self::address($package->name, $this->entries($package, $info['dev']), $version, $reference), 'extension' => 'zip', 'integrity' => null];
    }

    /**
     * The public address of the archive of a version.
     *
     * @param  list<array<string, mixed>>  $entries  The versions of the package, as Packagist describes them
     */
    public static function address(string $name, array $entries, string $version, ?string $reference): string
    {
        $entry = null;

        foreach ($entries as $candidate) {
            if (($candidate['version'] ?? null) === $version) {
                $entry = $candidate;

                break;
            }
        }

        $url = $entry['dist']['url'] ?? null;

        if (! is_string($url) || ($entry['dist']['type'] ?? null) !== 'zip') {
            throw new Refused(404, "{$name} {$version} has no zip archive on the public registry.");
        }

        $current = (string) ($entry['dist']['reference'] ?? '');

        // A lock file may name an older commit of a branch. Code hosts put the
        // commit in the address of the archive, so that one can be asked for.
        if ($reference !== null && $reference !== $current) {
            $isCommit = fn (string $value): bool => preg_match('/^[a-f0-9]{40}$/', $value) === 1;

            if (! $isCommit($reference) || ! $isCommit($current) || ! str_contains($url, $current)) {
                throw new Refused(404, "{$name} {$version} is no longer available as {$reference}. Update the package in your lock file.");
            }

            $url = str_replace($current, $reference, $url);
        }

        return $url;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function entries(Package $package, bool $dev): array
    {
        $entries = json_decode((string) @file_get_contents($package->directory().'/'.($dev ? 'dev' : 'stable').'.json'), true);

        return is_array($entries) ? array_values(array_filter($entries, 'is_array')) : [];
    }

    private function summarise(Package $package): void
    {
        $parser = new VersionParser;
        $before = $this->versions($package);
        $after = [];
        $latest = null;
        $description = null;

        foreach ([false, true] as $dev) {
            foreach ($this->entries($package, $dev) as $entry) {
                $version = $entry['version'] ?? null;

                if (! is_string($version) || $version === '') {
                    continue;
                }

                // When Packagist first saw the release: a tag can carry any date its author likes.
                $released = max((int) strtotime((string) ($entry['time'] ?? '')), (int) strtotime((string) ($entry['published-time'] ?? '')));

                $after[$version] = [
                    'released' => $released > 0 ? $released : null,
                    'reference' => $entry['dist']['reference'] ?? $entry['source']['reference'] ?? null,
                    'dev' => $dev,
                    'scripts' => false,
                ];

                $description ??= is_string($entry['description'] ?? null) ? $entry['description'] : null;

                if (! $dev) {
                    try {
                        $normalized = (string) ($entry['version_normalized'] ?? $parser->normalize($version));

                        if (VersionParser::parseStability($version) === 'stable' && ($latest === null || Comparator::greaterThan($normalized, $latest[1]))) {
                            $latest = [$version, $normalized];
                        }
                    } catch (Throwable) {
                        // Not a version Composer can order: it is served, it is just never "the latest".
                    }
                }
            }
        }

        $this->compare($package, $before, $after);
        Summary::write($package, $after);

        $package->versions_count = count($after);
        $package->latest_version = $latest[0] ?? null;
        $package->description = $description === null ? null : mb_substr($description, 0, 500);
        $package->changed_at = now();
        $package->revision = (int) ($package->revision ?? 1) + 1;
    }
}
