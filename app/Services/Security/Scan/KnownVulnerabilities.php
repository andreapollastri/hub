<?php

namespace App\Services\Security\Scan;

use App\Enums\Ecosystem;
use App\Models\Package;
use App\Services\Packages\Policy;
use App\Services\Packages\PolicyEngine;
use App\Services\Packages\Severity;
use App\Services\Packages\Upstream;
use App\Services\Packages\UpstreamException;
use Illuminate\Support\Facades\Cache;

/**
 * What is publicly known to be wrong with the packages of a lock file, from
 * the advisories of Packagist and of npm. The registries are told the names
 * of the public packages, and for npm their versions: never a private one.
 */
final class KnownVulnerabilities
{
    /** Hours an answer is good for. The same packages are in most projects of a team. */
    private const HOURS = 5;

    /** Names asked for in one request. */
    private const BATCH = 200;

    private readonly PolicyEngine $versions;

    public function __construct(private readonly Upstream $upstream)
    {
        $this->versions = new PolicyEngine(Policy::current());
    }

    /**
     * @param  array<string, list<array{version: string, dev: bool, from: string|null}>>  $packages
     * @return list<array{package: string, version: string, dev: bool, key: string, title: string, severity: string, link: string|null, cve: string|null, fixed: string|null}>
     *
     * @throws UpstreamException
     */
    public function in(Ecosystem $ecosystem, array $packages): array
    {
        $packages = $this->public($ecosystem, $packages);
        $advisories = $ecosystem === Ecosystem::Composer ? $this->composer(array_keys($packages)) : $this->npm($packages);
        $found = [];

        foreach ($packages as $name => $installed) {
            foreach ($installed as ['version' => $version, 'dev' => $dev]) {
                if ($ecosystem === Ecosystem::Composer && ($range = $this->versions->malware($name)) !== null && $this->versions->affects($ecosystem, $version, $range)) {
                    $found[] = ['package' => $name, 'version' => $version, 'dev' => $dev, 'key' => 'malware', 'title' => 'Reported as malware on Packagist', 'severity' => 'critical', 'link' => 'https://packagist.org/packages/'.$name, 'cve' => null, 'fixed' => null];
                }

                foreach ($advisories[$name] ?? [] as $advisory) {
                    if ($this->versions->affects($ecosystem, $version, $advisory['affected'])) {
                        $found[] = ['package' => $name, 'version' => $version, 'dev' => $dev, 'fixed' => $this->fixedIn($ecosystem, $version, $advisory['affected'])] + array_diff_key($advisory, ['affected' => 1]);
                    }
                }
            }
        }

        return $found;
    }

    /**
     * The ones that have advisories somewhere: installed from a public
     * registry, or from the mirror of it in this Hub.
     */
    private function public(Ecosystem $ecosystem, array $packages): array
    {
        $hosts = $ecosystem === Ecosystem::Composer ? ['packagist.org', 'repo.packagist.org'] : ['registry.npmjs.org', 'registry.yarnpkg.com'];
        $here = Package::where('ecosystem', $ecosystem->value)->get(['name', 'kind'])->mapWithKeys(fn (Package $package) => [$package->name => $package->isMirror()]);

        return array_filter($packages, function (array $installed, string $name) use ($hosts, $here) {
            if ($this->versions->policy->isReserved($name) || $here->get($name) === false) {
                return false;
            }

            // A lock file that does not say where a package comes from is about the public registry
            return $here->has($name) || $installed[0]['from'] === null || in_array(strtolower((string) parse_url($installed[0]['from'], PHP_URL_HOST)), $hosts, true);
        }, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * @param  list<string>  $names
     * @return array<string, list<array<string, string|null>>>
     */
    private function composer(array $names): array
    {
        return $this->remember('composer', array_combine($names, $names), function (array $names) {
            $answer = $this->upstream->post((string) config('hub.packages.composer.advisories'), ['packages' => array_values($names)], asForm: true);

            return array_map(fn (mixed $advisories) => collect(is_array($advisories) ? $advisories : [])
                ->filter(fn (mixed $advisory) => is_string($advisory['advisoryId'] ?? null) && is_string($advisory['affectedVersions'] ?? null))
                ->map(fn (array $advisory) => [
                    'key' => $advisory['cve'] ?? $advisory['advisoryId'], 'title' => mb_substr((string) ($advisory['title'] ?? 'Security advisory'), 0, 300),
                    'severity' => Severity::normalize($advisory['severity'] ?? null), 'link' => self::link($advisory['link'] ?? null), 'cve' => $advisory['cve'] ?? null, 'affected' => $advisory['affectedVersions'],
                ])->values()->all(), is_array($answer['advisories'] ?? null) ? $answer['advisories'] : []);
        });
    }

    /**
     * @return array<string, list<array<string, string|null>>>
     */
    private function npm(array $packages): array
    {
        $asked = array_map(fn (array $installed) => array_values(array_unique(array_column($installed, 'version'))), $packages);

        return $this->remember('npm', $asked, function (array $batch) {
            $answer = $this->upstream->post(rtrim((string) config('hub.packages.npm.upstream'), '/').'/-/npm/v1/security/advisories/bulk', $batch) ?? [];

            return array_map(fn (mixed $advisories) => collect(is_array($advisories) ? $advisories : [])
                ->filter(fn (mixed $advisory) => is_string($advisory['vulnerable_versions'] ?? null))
                ->map(fn (array $advisory) => [
                    'key' => preg_match('~/(GHSA-[a-z0-9-]+)$~', (string) ($advisory['url'] ?? ''), $m) === 1 ? $m[1] : 'npm-'.($advisory['id'] ?? '0'),
                    'title' => mb_substr((string) ($advisory['title'] ?? 'Security advisory'), 0, 300), 'severity' => Severity::normalize($advisory['severity'] ?? null),
                    'link' => self::link($advisory['url'] ?? null), 'cve' => null, 'affected' => $advisory['vulnerable_versions'],
                ])->values()->all(), $answer);
        });
    }

    /**
     * @param  array<string, mixed>  $asked  by name
     * @param  callable(array<string, mixed>): array<string, list<array<string, string|null>>>  $ask
     */
    private function remember(string $registry, array $asked, callable $ask): array
    {
        $key = fn (string $name): string => 'advisories:'.$registry.':'.sha1($name.json_encode($asked[$name]));
        $known = [];

        foreach (array_chunk(array_keys($asked), self::BATCH) as $names) {
            foreach (Cache::many(array_map($key, $names)) as $i => $cached) {
                $cache[$i] = $cached;
            }

            foreach ($names as $name) {
                $known[$name] = $cache[$key($name)] ?? null;
            }
        }

        foreach (array_chunk(array_keys(array_filter($known, is_null(...))), self::BATCH) as $names) {
            $answer = $ask(array_intersect_key($asked, array_flip($names)));

            foreach ($names as $name) {
                $known[$name] = $answer[$name] ?? [];
            }

            Cache::putMany(collect($names)->mapWithKeys(fn (string $name) => [$key($name) => $known[$name]])->all(), self::HOURS * 3600);
        }

        return $known;
    }

    /** The first version without the problem: where the range this one is in ends. */
    private function fixedIn(Ecosystem $ecosystem, string $version, string $affected): ?string
    {
        foreach (preg_split('/\s*\|\|?\s*/', $affected) ?: [] as $range) {
            if ($this->versions->affects($ecosystem, $version, $range)) {
                return preg_match('/<\s*v?(\d[\w.+-]*)/', $range, $m) === 1 ? $m[1] : null;
            }
        }

        return null;
    }

    private static function link(mixed $url): ?string
    {
        return is_string($url) && preg_match('~^https?://~', $url) === 1 ? mb_substr($url, 0, 500) : null;
    }
}
