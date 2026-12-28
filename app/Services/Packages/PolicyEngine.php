<?php

namespace App\Services\Packages;

use App\Enums\Ecosystem;
use App\Models\Package;
use App\Models\PackageAdvisory;
use App\Models\PackageFinding;
use App\Models\PackageVersion;
use App\Models\Setting;
use App\Services\Packages\Npm\Semver as NpmSemver;
use Composer\Semver\Constraint\Constraint;
use Composer\Semver\Constraint\ConstraintInterface;
use Composer\Semver\VersionParser;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Applies the rules to the versions of a mirrored package. What a version is
 * (its age, its commit, whether it runs scripts) comes from the upstream
 * document; what Hub learned about it (a scan, a decision) from the database.
 */
final class PolicyEngine
{
    public const MALWARE = 'packages.malware';

    private VersionParser $parser;

    /** @var array<string, ConstraintInterface|null> */
    private array $constraints = [];

    /** @var array<string, mixed>|null */
    private ?array $malware = null;

    public function __construct(public readonly Policy $policy)
    {
        $this->parser = new VersionParser;
    }

    /**
     * @param  array{released: ?int, reference: ?string, dev: bool, scripts: bool}  $info
     */
    public function verdict(Package $package, string $version, array $info): Verdict
    {
        return $this->verdicts($package, [$version => $info])[$version];
    }

    /**
     * @param  array<string, array{released: ?int, reference: ?string, dev: bool, scripts: bool}>  $versions
     * @return array<string, Verdict>
     */
    public function verdicts(Package $package, array $versions): array
    {
        if ($versions === []) {
            return [];
        }

        if (($whole = $this->package($package)) !== null && $whole->status === Verdict::BLOCKED) {
            // A blocked package serves nothing, whatever was approved before.
            return array_map(fn () => $whole, $versions);
        }

        if ($whole?->code === 'direct') {
            return array_map(fn () => $whole, $versions);
        }

        $query = $package->versions();
        $rows = (count($versions) === 1 ? $query->where('version', (string) array_key_first($versions)) : $query)
            ->get(['id', 'version', 'decision', 'decided_by', 'risk'])->keyBy('version');
        // Worst first: the first one that applies to a version is the one that decides.
        $advisories = $package->advisories()->get()->sortByDesc(fn (PackageAdvisory $advisory) => Severity::rank($advisory->severity))->values();
        $titles = $this->findingTitles($rows);
        $trusted = $this->policy->isTrusted($package->name);
        $cooldown = $this->policy->cooldownOf($package);
        $flagged = $package->ecosystem === Ecosystem::Composer ? $this->malware($package->name) : null;
        $verdicts = [];

        foreach ($versions as $version => $info) {
            $version = (string) $version;
            $row = $rows->get($version);

            $verdicts[$version] = match (true) {
                $row?->decision === PackageVersion::BLOCKED => Verdict::blocked('decision', 'Blocked by an administrator'),
                $row?->decision === PackageVersion::APPROVED => Verdict::allowed('approved', 'Approved by an administrator'),
                $whole !== null => $whole,
                default => $this->rules($package, $version, $info, $row, $advisories, $titles, $trusted, $cooldown, $flagged),
            };
        }

        return $verdicts;
    }

    /**
     * The advisories that affect one version, worst first.
     *
     * @param  Collection<int, PackageAdvisory>  $advisories
     * @return Collection<int, PackageAdvisory>
     */
    public function affecting(Package $package, string $version, Collection $advisories): Collection
    {
        return $advisories
            ->filter(fn (PackageAdvisory $advisory) => $this->affects($package->ecosystem, $version, $advisory->affected))
            ->sortByDesc(fn (PackageAdvisory $advisory) => Severity::rank($advisory->severity))
            ->values();
    }

    /**
     * What applies to every version of the package, if anything.
     */
    private function package(Package $package): ?Verdict
    {
        return match (true) {
            $package->status === Package::BLOCKED => Verdict::blocked('package', 'The package is blocked by an administrator'),
            $this->policy->isDenied($package->name) => Verdict::blocked('denied', 'The package is on the list of blocked names'),
            $this->policy->isDirect($package->name) => Verdict::allowed('direct', 'Direct: from the public registry, without the rules'),
            ! $this->policy->admits($package->ecosystem, $package->name) => Verdict::blocked('not-allowed', 'The package is not on the list of allowed names'),
            $package->status === Package::REQUESTED => Verdict::held('review', 'Waiting for an administrator to approve the package'),
            default => null,
        };
    }

    /**
     * @param  array{released: ?int, reference: ?string, dev: bool, scripts: bool}  $info
     * @param  Collection<int, PackageAdvisory>  $advisories
     * @param  array<int, string>  $titles
     */
    private function rules(Package $package, string $version, array $info, ?PackageVersion $row, Collection $advisories, array $titles, bool $trusted, int $cooldown, ?string $flagged): Verdict
    {
        if ($flagged !== null && $this->affects(Ecosystem::Composer, $version, $flagged)) {
            return Verdict::blocked('malware', 'Reported as malware on Packagist');
        }

        if ($row !== null && Severity::reaches($row->risk, $this->policy->scan)) {
            return Verdict::blocked('scan', 'Scan: '.($titles[$row->id] ?? 'a '.$row->risk.' finding'));
        }

        $advisory = $advisories->first(fn (PackageAdvisory $advisory) => $this->affects($package->ecosystem, $version, $advisory->affected));

        if ($advisory !== null && Severity::reaches($advisory->severity, $this->policy->advisories)) {
            return Verdict::blocked('advisory', trim(($advisory->cve ?? $advisory->key).' ('.$advisory->severity.'): '.$advisory->title));
        }

        if ($info['scripts'] && $this->policy->installScripts === 'block' && ! $trusted) {
            return Verdict::blocked('scripts', 'Runs a script when it is installed');
        }

        if ($info['dev']) {
            return $this->policy->devVersions ? Verdict::allowed() : Verdict::blocked('dev', 'Development versions are turned off');
        }

        if ($cooldown > 0 && $info['released'] !== null) {
            $until = $info['released'] + $cooldown * 86400;

            if ($until > now()->getTimestamp()) {
                return Verdict::held('cooldown', 'New release: served from '.gmdate('j M Y, H:i', $until).' UTC');
            }
        }

        return Verdict::allowed();
    }

    /** Whether a version is in a range, in the words of its registry. */
    public function affects(Ecosystem $ecosystem, string $version, string $range): bool
    {
        if ($ecosystem === Ecosystem::Npm) {
            return NpmSemver::satisfies($version, $range);
        }

        try {
            $this->constraints[$range] ??= $this->parser->parseConstraints($range);

            return $this->constraints[$range]->matches(new Constraint('==', $this->parser->normalize($version)));
        } catch (Throwable) {
            // A branch, or a range Composer cannot read: nothing to compare.
            return false;
        }
    }

    /**
     * The versions of a package on the malware list of Packagist, as one range.
     */
    public function malware(string $name): ?string
    {
        $this->malware ??= Setting::read(self::MALWARE);
        $range = $this->malware['list'][$name] ?? null;

        return is_string($range) && $range !== '' ? $range : null;
    }

    /**
     * The worst finding of each version that has findings, to say why it is refused.
     *
     * @param  Collection<string, PackageVersion>  $rows
     * @return array<int, string>
     */
    private function findingTitles(Collection $rows): array
    {
        $ids = $rows->filter(fn (PackageVersion $row) => Severity::reaches($row->risk, $this->policy->scan))->pluck('id');
        $titles = [];

        foreach ($ids->isEmpty() ? [] : PackageFinding::whereIn('package_version_id', $ids)->get(['package_version_id', 'severity', 'title']) as $finding) {
            $current = $titles[$finding->package_version_id] ?? null;

            if ($current === null || Severity::rank($finding->severity) > $current[0]) {
                $titles[$finding->package_version_id] = [Severity::rank($finding->severity), $finding->title];
            }
        }

        return array_map(fn (array $pair) => $pair[1], $titles);
    }
}
