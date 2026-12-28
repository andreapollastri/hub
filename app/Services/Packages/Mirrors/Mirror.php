<?php

namespace App\Services\Packages\Mirrors;

use App\Enums\Ecosystem;
use App\Models\Package;
use App\Models\PackageEvent;
use App\Models\PackageFinding;
use App\Models\PackageVersion;
use App\Models\User;
use App\Services\Packages\Advisories;
use App\Services\Packages\Policy;
use App\Services\Packages\PolicyEngine;
use App\Services\Packages\Refused;
use App\Services\Packages\Scan\Scanner;
use App\Services\Packages\Severity;
use App\Services\Packages\Summary;
use App\Services\Packages\Upstream;
use App\Services\Packages\UpstreamException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * The copy of a public registry that Hub keeps. A package enters it the
 * first time somebody asks for it, and an archive leaves it only after the
 * rules allowed its version and the scanner read it.
 */
abstract class Mirror
{
    /** Findings Hub makes by watching the public registry, not by reading an archive. */
    public const RETAGGED = 'upstream.retagged';

    public const CHANGED = 'upstream.changed';

    public function __construct(protected readonly Upstream $upstream, protected readonly Scanner $scanner, protected readonly Advisories $advisories) {}

    abstract public function ecosystem(): Ecosystem;

    /**
     * Ask the public registry for a package and store what it answers. False
     * when the registry does not have it. Sets attributes without saving them.
     */
    abstract protected function pull(Package $package): bool;

    /**
     * Where the archive of a version is fetched from.
     *
     * @param  array{released: ?int, reference: ?string, dev: bool, scripts: bool}  $info
     * @return array{url: string, extension: string, integrity: ?string}
     */
    abstract protected function source(Package $package, string $version, array $info, ?string $reference): array;

    /**
     * The package with this name. It is mirrored now if nobody asked for it
     * before and the rules allow it; null when it cannot be had.
     */
    public function find(string $name, ?User $user, Policy $policy): ?Package
    {
        $ecosystem = $this->ecosystem();

        if (($package = Package::named($ecosystem, $name)) !== null) {
            return $package;
        }

        if (! $ecosystem->accepts($name) || ! $policy->mirrors($ecosystem) || $policy->isReserved($name) || ! $policy->admits($ecosystem, $name)) {
            return null;
        }

        $package = new Package([
            'ecosystem' => $ecosystem,
            'name' => $name,
            'kind' => Package::MIRROR,
            'status' => $policy->newPackages === 'review' ? Package::REQUESTED : Package::ACTIVE,
        ]);

        if (! $this->pull($package)) {
            return null;
        }

        $package->requested_by = $user?->id;
        $package->checked_at = now();

        try {
            $package->save();
        } catch (UniqueConstraintViolationException) {
            // Two requests for the same new package at the same moment.
            return Package::named($ecosystem, $name);
        }

        $package->record($package->status === Package::REQUESTED ? PackageEvent::REQUESTED : PackageEvent::MIRRORED, $user);

        // Without advisories the package is still served: they are fetched again every night.
        rescue(fn () => $this->advisories->refresh([$package]), report: false);

        return $package;
    }

    /**
     * Look for news upstream, unless that was done a moment ago. When the
     * public registry does not answer, the mirror goes on with what it has.
     */
    public function refresh(Package $package, bool $force = false): void
    {
        $ttl = (int) config('hub.packages.metadata_ttl');

        if (! $force && $package->checked_at !== null && $package->checked_at->gt(now()->subSeconds($ttl))) {
            return;
        }

        try {
            if (! $this->pull($package)) {
                $package->sync_error = 'The public registry no longer has this package.';
            }
        } catch (UpstreamException $e) {
            $package->sync_error = mb_substr($e->getMessage(), 0, 500);
        }

        $package->checked_at = now();
        $package->save();
    }

    /**
     * @return array<string, array{released: ?int, reference: ?string, dev: bool, scripts: bool}>
     */
    public function versions(Package $package): array
    {
        return Summary::versions($package);
    }

    /**
     * The stored archive of a version, fetched and scanned now if this is the
     * first time it is asked for. Refuses what the rules do not allow.
     */
    public function archive(Package $package, string $version, ?string $reference, ?User $user, Policy $policy): PackageVersion
    {
        $info = $this->versions($package)[$version] ?? null;

        if ($info === null) {
            throw new Refused(404, "{$package->name} has no version {$version}.");
        }

        $engine = new PolicyEngine($policy);
        $this->assertAllowed($package, $version, $info, $engine, $user);

        $row = $this->row($package, $version);
        $pinned = ! $info['dev'] && $row->archivePath() !== null;

        if ($pinned && $reference !== null && $row->reference !== null && $reference !== $row->reference) {
            throw new Refused(404, "Hub stored {$package->name} {$version} as {$row->reference}, and that is the only one it serves. Update the package in your lock file.");
        }

        $want = $pinned ? $row->reference : ($reference ?? $info['reference']);

        if ($row->archivePath() === null || $row->reference !== $want || $row->scanner !== Scanner::VERSION) {
            Cache::lock('hub-package-version-'.$row->id, 900)->block(300, function () use ($package, $row, $version, $info, $want) {
                $this->store($package, $row->refresh(), $version, $info, $want);
            });

            // Again, now that the archive was read.
            $this->assertAllowed($package, $version, $info, $engine, $user);
        }

        $package->downloaded($row);

        return $row;
    }

    /**
     * Delete everything that is kept on disk for a package.
     */
    public function forget(Package $package): void
    {
        File::deleteDirectory($package->directory());
    }

    /**
     * Compare what the registry said before with what it says now. A release
     * that changes after it was published is how a stolen account is used.
     *
     * @param  array<string, array{released: ?int, reference: ?string, dev: bool, scripts: bool}>  $before
     * @param  array<string, array{released: ?int, reference: ?string, dev: bool, scripts: bool}>  $after
     */
    protected function compare(Package $package, array $before, array $after): void
    {
        if (! $package->exists) {
            return;
        }

        foreach ($after as $version => $info) {
            $version = (string) $version;
            $old = $before[$version] ?? null;

            if ($old === null || $info['dev'] || $old['reference'] === null || $info['reference'] === null || $old['reference'] === $info['reference']) {
                continue;
            }

            $row = $this->row($package, $version);
            $detail = $old['reference'].' → '.$info['reference'];

            if ($row->archivePath() !== null) {
                // Hub has the release as it was: it keeps serving that one.
                $this->flag($row, self::CHANGED, 'medium', 'The public registry now offers something else for this release. Hub keeps serving what it stored.', $detail);
            } elseif ($this->ecosystem() === Ecosystem::Npm || ($info['released'] ?? 0) < time() - 2 * 86400) {
                $this->flag($row, self::RETAGGED, 'high', 'The release changed on the public registry after it was published', $detail);
            } else {
                continue;
            }

            $package->record(PackageEvent::RETAGGED, null, $version, $detail);
        }
    }

    /**
     * @param  array{released: ?int, reference: ?string, dev: bool, scripts: bool}  $info
     * @return array{name?: string, version?: string, scripts?: bool|null}
     */
    protected function expectations(Package $package, string $version, array $info): array
    {
        return [];
    }

    /**
     * @param  array{released: ?int, reference: ?string, dev: bool, scripts: bool}  $info
     */
    private function assertAllowed(Package $package, string $version, array $info, PolicyEngine $engine, ?User $user): void
    {
        $verdict = $engine->verdict($package, $version, $info);

        if ($verdict->isAllowed()) {
            return;
        }

        $package->record(PackageEvent::REFUSED, $user, $version, $verdict->reason);

        throw new Refused(403, "{$package->name} {$version} is not served by this registry. {$verdict->reason}. An administrator can approve it under Packages.");
    }

    private function row(Package $package, string $version): PackageVersion
    {
        try {
            return $package->versions()->firstOrCreate(['version' => $version]);
        } catch (UniqueConstraintViolationException) {
            return $package->versions()->where('version', $version)->firstOrFail();
        }
    }

    /**
     * @param  array{released: ?int, reference: ?string, dev: bool, scripts: bool}  $info
     */
    private function store(Package $package, PackageVersion $row, string $version, array $info, ?string $want): void
    {
        $row->setRelation('package', $package);
        $path = $row->archivePath();

        if ($path === null || $row->reference !== $want) {
            $source = $this->source($package, $version, $info, $want);
            $directory = $package->directory().'/archives';
            $incoming = $directory.'/.incoming-'.bin2hex(random_bytes(6));

            try {
                $status = $this->upstream->download($source['url'], $incoming)['status'];
            } catch (UpstreamException $e) {
                throw new Refused(502, "The archive of {$package->name} {$version} could not be fetched: ".$e->getMessage());
            }

            if ($status !== Upstream::OK) {
                throw new Refused(404, "The public registry has no archive for {$package->name} {$version}.");
            }

            if (! $this->intact($incoming, $source['integrity'])) {
                @unlink($incoming);

                throw new Refused(502, "The archive of {$package->name} {$version} does not match the checksum the registry publishes for it.");
            }

            $hash = (string) hash_file('sha256', $incoming);
            $name = sha1($version).'-'.substr($hash, 0, 16).'.'.$source['extension'];
            $previous = $row->archive;

            rename($incoming, $directory.'/'.$name);

            if ($previous !== null && $previous !== $name) {
                @unlink($directory.'/'.$previous);
            }

            $row->forceFill([
                'reference' => $want,
                'archive' => $name,
                'archive_size' => filesize($directory.'/'.$name),
                'archive_sha256' => $hash,
                'released_at' => $info['released'] === null ? null : Carbon::createFromTimestamp($info['released']),
                'scanner' => null,
            ])->save();

            $path = $directory.'/'.$name;
        }

        if ($row->scanner === Scanner::VERSION) {
            return;
        }

        $result = $this->scanner->scan($path, $this->ecosystem(), $this->expectations($package, $version, $info));

        DB::transaction(function () use ($row, $result) {
            $row->findings()->where('rule', 'not like', 'upstream.%')->delete();
            $row->findings()->createMany($result->findings);

            $kept = $row->findings()->where('rule', 'like', 'upstream.%')->pluck('severity');
            $risk = $kept->reduce(fn (?string $worst, string $severity) => Severity::worst($worst, $severity), $result->risk());

            $row->forceFill(['scanned_at' => now(), 'scanner' => Scanner::VERSION, 'risk' => $risk])->save();
        });

        $package->touchRevision();

        if (Severity::reaches($result->risk(), 'high')) {
            $worst = collect($result->findings)->sortByDesc(fn (array $finding) => Severity::rank($finding['severity']))->first();

            $package->record(PackageEvent::FLAGGED, null, $version, $worst['title'].($worst['file'] === null ? '' : ' ('.$worst['file'].')'));
        }
    }

    private function flag(PackageVersion $row, string $rule, string $severity, string $title, string $detail): void
    {
        $row->findings()->where('rule', $rule)->delete();

        $finding = new PackageFinding(['rule' => $rule, 'severity' => $severity, 'title' => $title, 'excerpt' => mb_substr($detail, 0, 500)]);
        $finding->package_version_id = $row->id;
        $finding->save();

        $row->forceFill(['risk' => Severity::worst($row->risk, $severity)])->save();
    }

    /**
     * Whether a file is the one the registry describes: "sha512-…" as npm
     * writes it, or a bare SHA-1 in hexadecimal.
     */
    private function intact(string $path, ?string $integrity): bool
    {
        if ($integrity === null || $integrity === '') {
            return true;
        }

        if (preg_match('/^(sha1|sha256|sha384|sha512)-([A-Za-z0-9+\/=]+)$/', $integrity, $m) === 1) {
            return hash_equals($m[2], base64_encode((string) hash_file($m[1], $path, true)));
        }

        if (preg_match('/^[a-f0-9]{40}$/', $integrity) === 1) {
            return hash_equals($integrity, (string) hash_file('sha1', $path));
        }

        // A checksum in a form this server does not know proves nothing.
        return false;
    }
}
