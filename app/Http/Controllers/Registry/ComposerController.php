<?php

namespace App\Http\Controllers\Registry;

use App\Enums\Ecosystem;
use App\Http\Controllers\Controller;
use App\Models\Package;
use App\Services\Packages\Composer\ComposerPackages;
use App\Services\Packages\Direct;
use App\Services\Packages\Mirrors\ComposerMirror;
use App\Services\Packages\Policy;
use App\Services\Packages\Refused;
use App\Services\Packages\Registry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\Process;

/**
 * Hub as a Composer repository:
 *
 *   composer config repositories.hub composer https://hub.example.com/composer
 */
class ComposerController extends Controller
{
    public function __construct(private readonly Registry $registry, private readonly ComposerPackages $private, private readonly ComposerMirror $mirror, private readonly Direct $direct) {}

    /**
     * The file Composer reads first. With no list of packages in it, Composer
     * asks this server for every package it needs: that is what lets a
     * package be mirrored the first time a project wants it.
     */
    public function root(): JsonResponse
    {
        return response()->json([
            'packages' => [],
            'metadata-url' => url('/composer/p2').'/%package%.json',
            'security-advisories' => ['metadata' => false, 'api-url' => url('/composer/advisories')],
        ], 200, [], JSON_UNESCAPED_SLASHES);
    }

    public function metadata(Request $request, string $vendor, string $package): Response
    {
        $dev = str_ends_with($package, '~dev');
        $name = strtolower($vendor.'/'.($dev ? substr($package, 0, -4) : $package));

        if ($this->registry->isDirect(Ecosystem::Composer, $name, $policy = Policy::current())) {
            return redirect()->away($this->direct->composerDocument($name, $dev));
        }

        try {
            $found = $this->registry->resolve(Ecosystem::Composer, $name, $request->attributes->get('client'), $policy);
        } catch (Refused $e) {
            return $this->refuse($e);
        }

        $json = $found->isPrivate() ? $this->private->document($found, $dev) : $this->mirror->document($found, $dev, $policy);

        return response($json, 200, ['Content-Type' => 'application/json']);
    }

    public function dist(Request $request, string $vendor, string $package, string $reference, string $version): Response
    {
        $name = strtolower($vendor.'/'.$package);
        $file = str_replace('/', '-', $name).'-'.preg_replace('/[^A-Za-z0-9._-]+/', '-', $version).'.zip';

        try {
            if ($this->registry->isDirect(Ecosystem::Composer, $name, $policy = Policy::current())) {
                return redirect()->away($this->direct->composerArchive($name, $version, $reference === '-' ? null : $reference));
            }

            $found = $this->registry->resolve(Ecosystem::Composer, $name, $request->attributes->get('client'), $policy);

            if ($found->isPrivate()) {
                $row = $this->private->version($found, $version, $reference);
                $process = $found->repository->git()->archive($reference, str_replace('/', '-', $name).'-'.substr($reference, 0, 7));
                $found->downloaded($row);

                return response()->streamDownload(function () use ($process) {
                    $process->start();

                    foreach ($process->getIterator(Process::ITER_SKIP_ERR) as $chunk) {
                        echo $chunk;
                        flush();
                    }
                }, $file, ['Content-Type' => 'application/zip']);
            }

            $row = $this->mirror->archive($found, $version, $reference === '-' ? null : $reference, $request->user(), $policy);
        } catch (Refused $e) {
            return $this->refuse($e);
        }

        return response()->download((string) $row->archivePath(), $file, ['Content-Type' => 'application/zip']);
    }

    /**
     * What `composer audit` asks: the known advisories of some packages. The
     * answer comes from what this server fetched from Packagist; for the
     * direct packages, which it does not follow, Packagist is asked now.
     */
    public function advisories(Request $request): JsonResponse
    {
        $names = array_slice(array_filter((array) $request->input('packages', []), 'is_string'), 0, 2000);
        $policy = Policy::current();
        $direct = array_values(array_filter($names, fn (string $name) => $this->registry->isDirect(Ecosystem::Composer, $name, $policy)));
        $advisories = $this->direct->composerAdvisories($direct);

        $packages = Package::where('ecosystem', Ecosystem::Composer->value)->where('kind', Package::MIRROR)->whereIn('name', array_diff($names, $direct))->with('advisories')->get();

        foreach ($packages as $package) {
            foreach ($package->advisories as $advisory) {
                $advisories[$package->name][] = [
                    'advisoryId' => $advisory->key,
                    'packageName' => $package->name,
                    'remoteId' => $advisory->key,
                    'title' => $advisory->title,
                    'link' => $advisory->link,
                    'cve' => $advisory->cve,
                    'affectedVersions' => $advisory->affected,
                    'source' => 'Packagist',
                    'reportedAt' => ($advisory->reported_at ?? $advisory->created_at)->format('Y-m-d H:i:s'),
                    'composerRepository' => url('/composer'),
                    'severity' => $advisory->severity,
                    'sources' => [['name' => 'Packagist', 'remoteId' => $advisory->key]],
                ];
            }
        }

        return response()->json(['advisories' => (object) $advisories], 200, [], JSON_UNESCAPED_SLASHES);
    }

    private function refuse(Refused $e): Response
    {
        return response($e->getMessage()."\n", $e->status, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
