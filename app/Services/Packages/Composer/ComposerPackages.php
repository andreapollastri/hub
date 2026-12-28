<?php

namespace App\Services\Packages\Composer;

use App\Enums\Ecosystem;
use App\Enums\PipelineStatus;
use App\Models\Package;
use App\Models\PackageEvent;
use App\Models\PackageVersion;
use App\Models\Repository;
use App\Models\User;
use App\Services\Packages\Mirrors\ComposerMirror;
use App\Services\Packages\Refused;
use Composer\Semver\Comparator;
use Composer\Semver\VersionParser;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Private Composer packages. A package is a repository of this server that
 * has a composer.json: its tags are the versions and its branches the
 * development versions, the way Packagist reads a public repository.
 */
final class ComposerPackages
{
    /** What Composer needs from a composer.json to resolve and install a version. */
    private const FIELDS = [
        'name', 'description', 'keywords', 'homepage', 'license', 'authors', 'type', 'require', 'require-dev', 'conflict', 'replace',
        'provide', 'suggest', 'autoload', 'autoload-dev', 'bin', 'extra', 'include-path', 'target-dir', 'abandoned', 'funding', 'support',
    ];

    /**
     * Start serving a repository as a package.
     */
    public function publish(Repository $repository, User $user): Package
    {
        $branch = $this->defaultBranch($repository);
        $head = $repository->git()->resolveCommit($branch);
        $manifest = $head === null ? null : $this->manifest($repository, $head);
        $name = strtolower((string) ($manifest['name'] ?? ''));

        if ($manifest === null) {
            throw new Refused(422, "The branch {$branch} has no composer.json that can be read.");
        }

        if (! Ecosystem::Composer->accepts($name)) {
            throw new Refused(422, 'The composer.json has no valid "name". Composer names look like acme/shop-sdk.');
        }

        $existing = Package::named(Ecosystem::Composer, $name);

        if ($existing !== null && $existing->isMirror()) {
            throw new Refused(422, "{$name} is the name of a public package that is mirrored here. Rename the package, or delete the mirror first.");
        }

        if ($existing !== null) {
            throw new Refused(422, "{$name} is already published from another repository.");
        }

        $package = new Package(['ecosystem' => Ecosystem::Composer, 'name' => $name, 'kind' => Package::PRIVATE, 'status' => Package::ACTIVE]);
        $package->project_id = $repository->project_id;
        $package->repository_id = $repository->id;
        $package->save();

        $package->record(PackageEvent::PUBLISHED, $user, null, 'From '.$repository->project->slug.'/'.$repository->slug);
        $this->index($package);

        return $package;
    }

    /**
     * A push arrived: read the tags and branches of the repository again.
     */
    public function pushed(Repository $repository): void
    {
        Package::where('repository_id', $repository->id)->where('kind', Package::PRIVATE)->where('ecosystem', Ecosystem::Composer->value)->get()->each(fn (Package $package) => $this->index($package));
    }

    /**
     * Bring the versions of a package in line with the tags and branches of
     * its repository. Only what moved is read again.
     */
    public function index(Package $package): void
    {
        $repository = $package->repository;

        // An npm package can name a repository too: its versions are published, not read from tags.
        if ($repository === null || $package->ecosystem !== Ecosystem::Composer) {
            return;
        }

        $git = $repository->git();
        $default = $this->defaultBranch($repository);
        $parser = new VersionParser;
        $rows = $package->versions()->get()->keyBy('version');
        $seen = [];
        $latest = null;

        foreach ($git->refs() as $ref => $commit) {
            $isTag = str_starts_with($ref, 'refs/tags/');
            $short = substr($ref, strlen($isTag ? 'refs/tags/' : 'refs/heads/'));

            try {
                if ($isTag) {
                    $version = $short;
                    $normalized = $parser->normalize($short);
                } else {
                    $normalized = $parser->normalizeBranch($short);
                    $version = str_starts_with($normalized, 'dev-') ? 'dev-'.$short : preg_replace('/(\.9999999)+-dev$/', '.x-dev', $normalized);
                }
            } catch (Throwable) {
                // A tag that is not a version, such as "nightly".
                continue;
            }

            if (isset($seen[$version])) {
                continue;
            }

            $row = $rows->get($version);

            if ($row === null || $row->reference !== $commit) {
                $manifest = $this->manifest($repository, $commit);

                // A tag from before the repository was a package, or of another package, is not a version of this one.
                if ($manifest === null || strtolower((string) ($manifest['name'] ?? '')) !== $package->name) {
                    continue;
                }

                $row ??= $package->versions()->make(['version' => $version]);
                $row->fill([
                    'reference' => $commit,
                    'released_at' => Carbon::createFromTimestamp($git->lastCommit($commit)['date'] ?? time()),
                    'metadata' => array_intersect_key($manifest, array_flip(self::FIELDS)) + ['version_normalized' => $normalized] + ($isTag ? [] : ['dev' => true])
                        + (! $isTag && $short === $default ? ['default-branch' => true] : []),
                ]);
                $row->held = $isTag && $package->gated;
            }

            // Once it is out it stays out: only what waits is looked at again
            if ($row->held && (! $package->gated || $this->passed($repository, $commit))) {
                $row->held = false;
            }

            $row->save();
            $seen[$version] = true;

            if ($isTag && ! $row->held && VersionParser::parseStability($version) === 'stable' && ($latest === null || Comparator::greaterThan($normalized, $latest[1]))) {
                $latest = [$version, $normalized];
            }
        }

        $package->versions()->whereNotIn('version', array_map('strval', array_keys($seen)))->delete();

        $description = $rows->first()?->metadata['description'] ?? null;
        $head = $git->resolveCommit($default);

        if ($head !== null && is_string($current = $this->manifest($repository, $head)['description'] ?? null)) {
            $description = $current;
        }

        $package->forceFill([
            'versions_count' => count($seen),
            'latest_version' => $latest[0] ?? null,
            'description' => is_string($description) ? mb_substr($description, 0, 500) : null,
            'changed_at' => now(),
            'revision' => $package->revision + 1,
        ])->save();
    }

    /**
     * Whether the code of a commit is good: the last pipeline that finished on it passed.
     */
    private function passed(Repository $repository, string $commit): bool
    {
        return $repository->pipelineRuns()->where('commit_sha', $commit)
            ->whereIn('status', [PipelineStatus::Passed->value, PipelineStatus::Failed->value])->latest('id')->value('status') === PipelineStatus::Passed;
    }

    /** What a version that is held is waiting for, in words. */
    public function waitsFor(Package $package, PackageVersion $version): string
    {
        $run = $package->repository?->pipelineRuns()->where('commit_sha', (string) $version->reference)->latest('id')->first();

        return match (true) {
            $run === null => 'No pipeline ran on this commit, and the package waits for one that passes.',
            $run->isActive() => "Waits for pipeline #{$run->number}.",
            default => "Pipeline #{$run->number} did not pass.",
        };
    }

    /**
     * What Composer gets when it asks for the versions of a private package.
     */
    public function document(Package $package, bool $dev): string
    {
        $repository = $package->repository;
        $source = $repository === null ? null : url('/git/'.$repository->project->slug.'/'.$repository->slug.'.git');
        $versions = [];

        foreach ($package->versions()->where('held', false)->orderByDesc('released_at')->get() as $row) {
            $metadata = (array) $row->metadata;

            if (! empty($metadata['dev']) !== $dev) {
                continue;
            }

            unset($metadata['dev']);

            $versions[] = ['name' => $package->name, 'version' => $row->version] + $metadata + [
                'time' => $row->released_at?->toIso8601String(),
                'dist' => ['type' => 'zip', 'url' => ComposerMirror::distUrl($package->name, $row->version, $row->reference), 'reference' => (string) $row->reference, 'shasum' => ''],
            ] + ($source === null ? [] : ['source' => ['type' => 'git', 'url' => $source, 'reference' => (string) $row->reference]]);
        }

        return (string) json_encode(['minified' => 'composer/2.0', 'packages' => [$package->name => Metadata::minify($versions)]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The version a download asks for. The commit in the address must be one
     * this package was published at.
     */
    public function version(Package $package, string $version, string $reference): PackageVersion
    {
        $row = $package->versions()->where('version', $version)->first();

        if ($row === null || $package->repository === null) {
            throw new Refused(404, "{$package->name} has no version {$version}.");
        }

        if ($row->held) {
            throw new Refused(403, "{$package->name} {$version} is not out yet. ".$this->waitsFor($package, $row));
        }

        // A branch moves on: a lock file may still name a commit from before.
        if ($row->reference !== $reference && (empty($row->metadata['dev']) || preg_match('/^[a-f0-9]{40}$/', $reference) !== 1 || $package->repository->git()->resolveCommit($reference) !== $reference)) {
            throw new Refused(404, "{$package->name} {$version} is not available as {$reference}.");
        }

        return $row;
    }

    private function defaultBranch(Repository $repository): string
    {
        return $repository->default_branch ?: ($repository->git()->headBranch() ?? 'main');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function manifest(Repository $repository, string $commit): ?array
    {
        $blob = $repository->git()->blob($commit, 'composer.json', 512 * 1024);
        $manifest = is_string($blob['content'] ?? null) ? json_decode($blob['content'], true) : null;

        return is_array($manifest) ? $manifest : null;
    }
}
