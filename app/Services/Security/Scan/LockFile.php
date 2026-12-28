<?php

namespace App\Services\Security\Scan;

use App\Enums\Ecosystem;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * The packages a project installs, as its lock file names them.
 *
 * Only the ones that came from a public registry, or from the mirror of it
 * in this Hub, have advisories: the name of a private one is never asked to
 * anybody.
 */
final class LockFile
{
    public const NAMES = ['composer.lock', 'package-lock.json', 'npm-shrinkwrap.json', 'yarn.lock', 'pnpm-lock.yaml'];

    /** Bytes of a lock file that are read. The ones of real projects are below. */
    public const LIMIT = 15 * 1024 * 1024;

    /**
     * @return array{0: Ecosystem, 1: array<string, list<array{version: string, dev: bool, from: string|null}>>}|null
     */
    public static function read(string $path, string $contents): ?array
    {
        try {
            return match (basename($path)) {
                'composer.lock' => [Ecosystem::Composer, self::composer($contents)],
                'package-lock.json', 'npm-shrinkwrap.json' => [Ecosystem::Npm, self::npm($contents)],
                'yarn.lock' => [Ecosystem::Npm, self::yarn($contents)],
                'pnpm-lock.yaml' => [Ecosystem::Npm, self::pnpm($contents)],
                default => null,
            };
        } catch (Throwable) {
            // A file with that name that is something else
            return null;
        }
    }

    private static function composer(string $contents): array
    {
        $lock = json_decode($contents, true);
        $packages = [];

        foreach (['packages' => false, 'packages-dev' => true] as $key => $dev) {
            foreach (is_array($lock[$key] ?? null) ? $lock[$key] : [] as $package) {
                if (is_string($package['name'] ?? null) && is_string($package['version'] ?? null)) {
                    $packages[strtolower($package['name'])][] = ['version' => $package['version'], 'dev' => $dev, 'from' => $package['notification-url'] ?? $package['dist']['url'] ?? null];
                }
            }
        }

        return $packages;
    }

    private static function npm(string $contents): array
    {
        $lock = json_decode($contents, true);
        $packages = [];

        // Versions 2 and 3 of the format: the paths under node_modules
        foreach (is_array($lock['packages'] ?? null) ? $lock['packages'] : [] as $path => $package) {
            if (($at = strrpos((string) $path, 'node_modules/')) !== false && is_string($package['version'] ?? null) && ! ($package['link'] ?? false)) {
                $packages[$package['name'] ?? substr((string) $path, $at + 13)][] = ['version' => $package['version'], 'dev' => (bool) ($package['dev'] ?? false), 'from' => $package['resolved'] ?? null];
            }
        }

        // Version 1: a tree
        $walk = function (array $tree) use (&$walk, &$packages): void {
            foreach ($tree as $name => $package) {
                if (is_string($package['version'] ?? null)) {
                    $packages[$name][] = ['version' => $package['version'], 'dev' => (bool) ($package['dev'] ?? false), 'from' => $package['resolved'] ?? null];
                }

                $walk(is_array($package['dependencies'] ?? null) ? $package['dependencies'] : []);
            }
        };

        if ($packages === []) {
            $walk(is_array($lock['dependencies'] ?? null) ? $lock['dependencies'] : []);
        }

        return $packages;
    }

    private static function yarn(string $contents): array
    {
        $packages = [];

        // An entry begins at the margin with what was asked for: "@scope/name@^1.0", name@npm:^1.0:
        foreach (preg_split('/\n(?=\S)/', $contents) ?: [] as $entry) {
            if (preg_match('/^"?((?:@[^\/@\s"]+\/)?[^@\s"]+)@/', $entry, $name) === 1 && preg_match('/^\s+version:?\s+"?([^"\s]+)"?/m', $entry, $version) === 1) {
                preg_match('/^\s+(?:resolved|resolution):?\s+"([^"]+)"/m', $entry, $from);
                $packages[$name[1]][] = ['version' => $version[1], 'dev' => false, 'from' => str_contains($from[1] ?? '', '://') ? $from[1] : null];
            }
        }

        return $packages;
    }

    private static function pnpm(string $contents): array
    {
        $packages = [];

        foreach (array_keys((array) (Yaml::parse($contents)['packages'] ?? [])) as $key) {
            if (preg_match('/^\/?((?:@[^\/@]+\/)?[^\/@]+)[@\/](\d[^(_]*)/', (string) $key, $m) === 1) {
                $packages[$m[1]][] = ['version' => $m[2], 'dev' => false, 'from' => null];
            }
        }

        return $packages;
    }
}
