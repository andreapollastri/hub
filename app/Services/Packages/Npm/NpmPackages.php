<?php

namespace App\Services\Packages\Npm;

use App\Enums\Ecosystem;
use App\Models\Package;
use App\Models\PackageEvent;
use App\Models\PackageVersion;
use App\Models\Project;
use App\Services\Packages\Client;
use App\Services\Packages\Mirrors\NpmMirror;
use App\Services\Packages\Policy;
use App\Services\Packages\Refused;
use App\Services\Packages\Scan\ArchiveReader;
use App\Services\Packages\Summary;
use Illuminate\Database\UniqueConstraintViolationException;
use Throwable;

/**
 * Private npm packages, published with `npm publish` into a project.
 */
final class NpmPackages
{
    /**
     * Take what `npm publish` sends: a document with one new version and its
     * archive, base64 encoded.
     *
     * @param  array<string, mixed>  $body
     */
    public function publish(Project $project, Client $client, string $name, array $body, Policy $policy): PackageVersion
    {
        if (preg_match('{^@[a-z0-9~-][a-z0-9._~-]*/[a-z0-9~-][a-z0-9._~-]*$}D', $name) !== 1) {
            throw new Refused(422, 'Private packages need a scope and a lower-case name, such as @acme/ui-kit.');
        }

        if (! $policy->isReserved($name)) {
            $scope = explode('/', $name)[0];

            throw new Refused(403, "{$name} is not a private name on this registry. An administrator adds {$scope}/* to the reserved names under Packages, Rules: then the name can never be taken from the public registry.");
        }

        $versions = is_array($body['versions'] ?? null) ? $body['versions'] : [];
        $attachments = is_array($body['_attachments'] ?? null) ? $body['_attachments'] : [];

        if (count($versions) !== 1 || count($attachments) !== 1) {
            throw new Refused(422, 'One version and one archive are published at a time.');
        }

        $version = (string) array_key_first($versions);
        $manifest = reset($versions);
        $data = base64_decode((string) (reset($attachments)['data'] ?? ''), true);

        if (! is_array($manifest) || Semver::parse($version) === null || ($manifest['name'] ?? null) !== $name || ($manifest['version'] ?? null) !== $version) {
            throw new Refused(422, 'The document does not describe one version of '.$name.'.');
        }

        if ($data === false || $data === '') {
            throw new Refused(422, 'The archive is missing or is not valid base64.');
        }

        $package = Package::named(Ecosystem::Npm, $name);

        if ($package !== null && ($package->isMirror() || $package->project_id !== $project->id)) {
            throw new Refused(403, $package->isMirror()
                ? "{$name} is mirrored from the public registry. Delete the mirror before publishing a private package with this name."
                : "{$name} belongs to another project.");
        }

        if ($package?->gated && ! $client->isPipeline) {
            throw new Refused(403, "New versions of {$name} come from a pipeline. Put `npm publish` in a step of its .hub.yml.");
        }

        if ($package?->versions()->where('version', $version)->exists()) {
            throw new Refused(403, "You cannot publish over the previously published version {$version}.");
        }

        $this->assertArchive($data, $name, $version);

        if ($package === null) {
            $package = new Package(['ecosystem' => Ecosystem::Npm, 'name' => $name, 'kind' => Package::PRIVATE, 'status' => Package::ACTIVE]);
            $package->project_id = $project->id;
            $package->save();
        }

        $integrity = 'sha512-'.base64_encode(hash('sha512', $data, true));
        $file = sha1($version).'-'.substr(hash('sha256', $data), 0, 16).'.tgz';

        Summary::put($package->directory().'/archives/'.$file, $data);

        unset($manifest['_id'], $manifest['_nodeVersion'], $manifest['_npmVersion'], $manifest['readme'], $manifest['readmeFilename']);
        $manifest['dist'] = ['integrity' => $integrity, 'shasum' => sha1($data)];

        $row = $package->versions()->make(['version' => $version, 'reference' => $integrity, 'metadata' => $manifest, 'released_at' => now()]);
        $row->archive = $file;
        $row->archive_size = strlen($data);
        $row->archive_sha256 = hash('sha256', $data);

        try {
            $row->save();
        } catch (UniqueConstraintViolationException) {
            throw new Refused(403, "You cannot publish over the previously published version {$version}.");
        }

        $tags = (array) $package->tags;

        foreach (is_array($body['dist-tags'] ?? null) ? $body['dist-tags'] : ['latest' => $version] as $tag => $target) {
            if (is_string($tag) && $target === $version) {
                $tags[$tag] = $version;
            }
        }

        $package->forceFill([
            'tags' => $tags,
            'latest_version' => $tags['latest'] ?? $version,
            'versions_count' => $package->versions()->count(),
            'description' => is_string($manifest['description'] ?? null) ? mb_substr($manifest['description'], 0, 500) : $package->description,
            'changed_at' => now(),
            'revision' => $package->revision + 1,
        ])->save();

        $package->record(PackageEvent::PUBLISHED, $client->user, $version, $client->isPipeline ? $client->label : null);
        $row->setRelation('package', $package);

        return $row;
    }

    /**
     * What a client gets when it asks for a private package.
     */
    public function document(Package $package): string
    {
        $versions = $time = [];

        foreach ($package->versions()->orderBy('released_at')->get() as $row) {
            $manifest = (array) $row->metadata;
            $manifest['dist'] = ['tarball' => NpmMirror::tarballUrl($package->name, $row->version)] + (array) ($manifest['dist'] ?? []);

            foreach (['dependencies', 'devDependencies', 'optionalDependencies', 'peerDependencies', 'peerDependenciesMeta', 'bin', 'engines', 'scripts'] as $map) {
                if (isset($manifest[$map]) && is_array($manifest[$map])) {
                    $manifest[$map] = (object) $manifest[$map];
                }
            }

            $versions[$row->version] = $manifest;
            $time[$row->version] = $row->released_at?->format('Y-m-d\TH:i:s.000\Z');
        }

        $modified = ($package->changed_at ?? $package->updated_at)->format('Y-m-d\TH:i:s.000\Z');

        return (string) json_encode([
            'name' => $package->name,
            'description' => $package->description,
            'dist-tags' => (object) array_intersect((array) $package->tags, array_map('strval', array_keys($versions))),
            'versions' => (object) $versions,
            'time' => (object) (['modified' => $modified] + array_filter($time)),
            'modified' => $modified,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The archive must be a readable npm package that says the same name and
     * version as the document it came with.
     */
    private function assertArchive(string $data, string $name, string $version): void
    {
        $temporary = tempnam(sys_get_temp_dir(), 'hub-publish-');
        file_put_contents($temporary, $data);

        try {
            $reader = ArchiveReader::open($temporary);
            $manifest = null;

            foreach ($reader->entries() as $entry) {
                if (preg_match('{^[^/]+/package\.json$}', $entry->path) === 1) {
                    $manifest = json_decode($reader->read(1024 * 1024), true);

                    break;
                }
            }

            $reader->close();
        } catch (Throwable) {
            throw new Refused(422, 'The archive is not a gzipped tar that can be read.');
        } finally {
            @unlink($temporary);
        }

        if (! is_array($manifest) || ($manifest['name'] ?? null) !== $name || ($manifest['version'] ?? null) !== $version) {
            throw new Refused(422, "The package.json inside the archive does not say {$name} {$version}.");
        }
    }
}
