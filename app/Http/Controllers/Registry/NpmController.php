<?php

namespace App\Http\Controllers\Registry;

use App\Enums\Ecosystem;
use App\Http\Controllers\Controller;
use App\Models\Package;
use App\Models\Project;
use App\Models\Repository;
use App\Services\Packages\Direct;
use App\Services\Packages\Mirrors\NpmMirror;
use App\Services\Packages\Npm\NpmPackages;
use App\Services\Packages\Policy;
use App\Services\Packages\Refused;
use App\Services\Packages\Registry;
use App\Services\Packages\Upstream;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Hub as an npm registry:
 *
 *   npm config set registry https://hub.example.com/npm/
 */
class NpmController extends Controller
{
    public function __construct(private readonly Registry $registry, private readonly NpmPackages $private, private readonly NpmMirror $mirror, private readonly Direct $direct) {}

    public function ping(): JsonResponse
    {
        return response()->json((object) []);
    }

    public function whoami(Request $request): JsonResponse
    {
        $client = $request->attributes->get('client');

        return response()->json(['username' => $client->isPipeline ? $client->label : ($client->user->email ?? $client->label)]);
    }

    public function document(Request $request, string $name): Response
    {
        try {
            if ($this->registry->isDirect(Ecosystem::Npm, $name, $policy = Policy::current())) {
                return $this->direct->npmDocument($name, str_contains((string) $request->header('Accept'), 'application/vnd.npm.install-v1+json'), $request->header('If-None-Match'));
            }

            $package = $this->registry->resolve(Ecosystem::Npm, $name, $request->attributes->get('client'), $policy);
        } catch (Refused $e) {
            return $this->refuse($e);
        }

        if ($package->isPrivate()) {
            return response($this->private->document($package), 200, ['Content-Type' => 'application/json']);
        }

        return response()->file($this->mirror->document($package, $policy), ['Content-Type' => 'application/json']);
    }

    public function tarball(Request $request, string $name, string $file): Response
    {
        $prefix = NpmMirror::basename($name).'-';

        try {
            if (! str_starts_with($file, $prefix)) {
                throw new Refused(404, "{$file} is not an archive of {$name}.");
            }

            if ($this->registry->isDirect(Ecosystem::Npm, $name, $policy = Policy::current())) {
                return redirect()->away($this->direct->npmArchive($name, $file));
            }

            $version = substr($file, strlen($prefix), -4);
            $package = $this->registry->resolve(Ecosystem::Npm, $name, $request->attributes->get('client'), $policy);

            if ($package->isPrivate()) {
                $row = $package->versions()->where('version', $version)->first();

                if ($row?->archivePath() === null) {
                    throw new Refused(404, "{$name} has no version {$version}.");
                }

                $package->downloaded($row);
            } else {
                $row = $this->mirror->archive($package, $version, null, $request->user(), $policy);
            }
        } catch (Refused $e) {
            return $this->refuse($e);
        }

        return response()->download((string) $row->archivePath(), $file, ['Content-Type' => 'application/octet-stream']);
    }

    /**
     * `npm publish` to the registry itself. The project a new package goes
     * into is the one of the repository its package.json names; a package
     * that exists stays where it is.
     */
    public function publish(Request $request, string $name): JsonResponse
    {
        return $this->receive($request, $name, null);
    }

    /**
     * `npm publish` with the project in the address, for a package whose
     * code is not in a repository of this server:
     *
     *   npm publish --registry https://hub.example.com/npm/-/projects/<project>/
     */
    public function publishInto(Request $request, string $project, string $name): JsonResponse
    {
        return $this->receive($request, $name, $project);
    }

    private function receive(Request $request, string $name, ?string $slug): JsonResponse
    {
        try {
            if ((int) $request->header('Content-Length', '0') > (int) config('hub.packages.max_publish_bytes') * 1.4) {
                throw new Refused(413, 'The archive is larger than this server accepts.');
            }

            $body = json_decode($request->getContent(), true);
            $body = is_array($body) ? $body : [];
            $repository = null;

            if ($slug !== null) {
                $project = Project::where('slug', $slug)->first();
            } else {
                [$project, $repository] = $this->home($request, $name, $body);
            }

            $client = $request->attributes->get('client');

            if ($project === null || ! $client->sees($project)) {
                throw new Refused(404, $client->isPipeline
                    ? 'A pipeline publishes into its own project only.'
                    : 'This server has no such project, or you are not a member of it.');
            }

            if (! $client->publishesIn($project)) {
                throw new Refused(403, 'Your role in this project does not allow publishing.');
            }

            $row = $this->private->publish($project, $client, $name, $body, Policy::current());

            if ($repository !== null && $row->package->repository_id === null) {
                $row->package->forceFill(['repository_id' => $repository->id])->save();
            }
        } catch (Refused $e) {
            return $this->refuse($e);
        }

        return response()->json(['ok' => true, 'id' => $name, 'version' => $row->version], 201);
    }

    /**
     * Where a package published to the registry itself belongs.
     *
     * @param  array<string, mixed>  $body
     * @return array{0: ?Project, 1: ?Repository}
     */
    private function home(Request $request, string $name, array $body): array
    {
        $existing = Package::named(Ecosystem::Npm, $name);

        if ($existing !== null && $existing->isPrivate()) {
            return [$existing->project, null];
        }

        $manifest = is_array($body['versions'] ?? null) ? reset($body['versions']) : null;
        $address = is_array($manifest) ? ($manifest['repository']['url'] ?? $manifest['repository'] ?? null) : null;

        // "https://hub.example.com/git/shop/ui-kit.git", with or without the "git+" npm adds.
        if (is_string($address) && preg_match('{^(?:git\+)?https?://([^/]+)/git/([A-Za-z0-9._-]+)/([A-Za-z0-9._-]+?)(?:\.git)?/?$}', $address, $m) === 1 && strcasecmp($m[1], $request->getHttpHost()) === 0) {
            $project = Project::where('slug', $m[2])->first();

            return [$project, $project?->repositories()->where('slug', $m[3])->first()];
        }

        throw new Refused(422, "Hub cannot tell which project {$name} belongs to. Set \"repository\" in its package.json to the address of its repository on this server (".url('/git').'/<project>/<repository>.git), or publish with --registry '.url('/npm/-/projects').'/<project>/');
    }

    /**
     * What `npm audit` and `npm install` ask: the advisories of the packages
     * of a project. The question is passed on to the public registry, without
     * the names of the private packages: those are nobody else's business.
     */
    public function audit(Request $request, Upstream $upstream): JsonResponse
    {
        $content = $request->getContent();

        if (strcasecmp((string) $request->header('Content-Encoding'), 'gzip') === 0) {
            $content = (string) @gzdecode($content);
        }

        $asked = json_decode($content, true);
        $asked = is_array($asked) ? array_filter($asked, fn ($versions, $name) => is_string($name) && is_array($versions) && Ecosystem::Npm->accepts($name), ARRAY_FILTER_USE_BOTH) : [];

        $policy = Policy::current();
        $private = Package::where('ecosystem', Ecosystem::Npm->value)->where('kind', Package::PRIVATE)->whereIn('name', array_keys($asked))->pluck('name')->flip();
        $public = array_filter($asked, fn (string $name) => ! $private->has($name) && ! $policy->isReserved($name), ARRAY_FILTER_USE_KEY);

        if ($public === [] || ! $policy->npmMirror) {
            return response()->json((object) []);
        }

        try {
            $answer = $upstream->post(rtrim((string) config('hub.packages.npm.upstream'), '/').'/-/npm/v1/security/advisories/bulk', $public);
        } catch (Throwable) {
            // An audit that cannot be answered must not stop an install.
            $answer = null;
        }

        return response()->json((object) ($answer ?? []), 200, [], JSON_UNESCAPED_SLASHES);
    }

    private function refuse(Refused $e): JsonResponse
    {
        return response()->json(['error' => $e->getMessage()], $e->status);
    }
}
