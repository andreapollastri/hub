<?php

namespace App\Services\Packages;

use App\Enums\Ecosystem;
use App\Models\Package;
use App\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Fetches what is publicly known to be wrong with the mirrored packages:
 * the security advisories of Packagist and of npm, and the list of packages
 * Packagist removed as malware.
 */
final class Advisories
{
    public function __construct(private readonly Upstream $upstream) {}

    /**
     * @param  iterable<Package>  $packages  Mirrors of either registry
     */
    public function refresh(iterable $packages): void
    {
        $mirrors = collect($packages)->filter(fn (Package $package) => $package->isMirror());

        foreach ($mirrors->where('ecosystem', Ecosystem::Composer)->chunk(50) as $chunk) {
            $this->composer($chunk->values());
        }

        $this->npm($mirrors->where('ecosystem', Ecosystem::Npm)->values());
    }

    /**
     * Packagist publishes the versions it removed as malware. A version on
     * that list is refused even if this server stored it before it was found.
     */
    public function refreshMalwareList(): int
    {
        $answer = $this->upstream->get((string) config('hub.packages.composer.malware'));
        $list = $answer['status'] === Upstream::OK ? (json_decode($answer['body'], true)['filter']['malware'] ?? null) : null;

        if (! is_array($list)) {
            throw new UpstreamException('The malware list of Packagist could not be read.');
        }

        $list = array_filter($list, fn ($range, $name) => is_string($range) && is_string($name), ARRAY_FILTER_USE_BOTH);
        $before = Setting::read(PolicyEngine::MALWARE)['list'] ?? [];

        Setting::write(PolicyEngine::MALWARE, ['fetched_at' => time(), 'list' => $list]);

        if ($before != $list) {
            Package::where('ecosystem', Ecosystem::Composer->value)->whereIn('name', array_keys($list + $before))->increment('revision');
        }

        return count($list);
    }

    /**
     * @param  Collection<int, Package>  $packages
     */
    private function composer(Collection $packages): void
    {
        $answer = $this->upstream->post((string) config('hub.packages.composer.advisories'), ['packages' => $packages->pluck('name')->all()], asForm: true);
        $found = is_array($answer['advisories'] ?? null) ? $answer['advisories'] : [];

        foreach ($packages as $package) {
            $rows = [];

            foreach (is_array($found[$package->name] ?? null) ? $found[$package->name] : [] as $advisory) {
                if (! is_string($advisory['advisoryId'] ?? null) || ! is_string($advisory['affectedVersions'] ?? null)) {
                    continue;
                }

                $rows[$advisory['advisoryId']] = [
                    'title' => mb_substr((string) ($advisory['title'] ?? 'Security advisory'), 0, 500),
                    'link' => is_string($advisory['link'] ?? null) ? mb_substr($advisory['link'], 0, 500) : null,
                    'cve' => is_string($advisory['cve'] ?? null) ? mb_substr($advisory['cve'], 0, 40) : null,
                    'severity' => Severity::normalize($advisory['severity'] ?? null),
                    'affected' => $advisory['affectedVersions'],
                    'reported_at' => $this->date($advisory['reportedAt'] ?? null),
                ];
            }

            $this->store($package, $rows);
        }
    }

    /**
     * npm answers with the advisories that touch any of the versions it is
     * given, so it is given all of them.
     *
     * @param  Collection<int, Package>  $packages
     */
    private function npm(Collection $packages): void
    {
        $url = rtrim((string) config('hub.packages.npm.upstream'), '/').'/-/npm/v1/security/advisories/bulk';
        $batch = [];
        $size = 0;

        $send = function () use (&$batch, &$size, $url) {
            if ($batch === []) {
                return;
            }

            $answer = $this->upstream->post($url, array_map(fn (array $pair) => $pair[1], $batch)) ?? [];

            foreach ($batch as $name => [$package]) {
                $rows = [];

                foreach (is_array($answer[$name] ?? null) ? $answer[$name] : [] as $advisory) {
                    if (! is_string($advisory['vulnerable_versions'] ?? null)) {
                        continue;
                    }

                    $link = is_string($advisory['url'] ?? null) ? $advisory['url'] : null;
                    $key = $link !== null && preg_match('{/(GHSA-[a-z0-9-]+)$}', $link, $m) === 1 ? $m[1] : 'npm-'.($advisory['id'] ?? md5((string) json_encode($advisory)));

                    $rows[$key] = [
                        'title' => mb_substr((string) ($advisory['title'] ?? 'Security advisory'), 0, 500),
                        'link' => $link === null ? null : mb_substr($link, 0, 500),
                        'cve' => null,
                        'severity' => Severity::normalize($advisory['severity'] ?? null),
                        'affected' => $advisory['vulnerable_versions'],
                        'reported_at' => null,
                    ];
                }

                $this->store($package, $rows);
            }

            $batch = [];
            $size = 0;
        };

        foreach ($packages as $package) {
            $versions = array_map('strval', array_keys(Summary::versions($package)));

            if ($versions === []) {
                continue;
            }

            $batch[$package->name] = [$package, $versions];
            $size += strlen($package->name) + array_sum(array_map('strlen', $versions)) + 4 * count($versions);

            if ($size > 200000) {
                $send();
            }
        }

        $send();
    }

    /**
     * @param  array<string, array<string, mixed>>  $rows  Advisories by their identifier
     */
    private function store(Package $package, array $rows): void
    {
        $existing = $package->advisories()->get()->keyBy('key');
        $changed = false;

        foreach ($rows as $key => $attributes) {
            $advisory = $existing->get($key) ?? $package->advisories()->make(['key' => $key]);
            $advisory->fill($attributes);

            if (! $advisory->exists || $advisory->isDirty()) {
                $advisory->save();
                $changed = true;
            }
        }

        $gone = $existing->keys()->diff(array_keys($rows));

        if ($gone->isNotEmpty()) {
            $package->advisories()->whereIn('key', $gone)->delete();
            $changed = true;
        }

        $package->advisories_at = now();

        if ($changed) {
            $package->revision++;
        }

        $package->save();
    }

    private function date(mixed $value): ?Carbon
    {
        try {
            return is_string($value) && $value !== '' ? Carbon::parse($value, 'UTC') : null;
        } catch (Throwable) {
            return null;
        }
    }
}
