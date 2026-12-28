<?php

namespace App\Services\Packages;

use App\Models\Package;

/**
 * The few facts about every version of a mirrored package that the rules
 * need, kept in a small file next to the upstream document so that the
 * document itself, which can be very large, is read as seldom as possible.
 */
final class Summary
{
    /** @var array<string, array{0: int, 1: array<string, array{released: ?int, reference: ?string, dev: bool, scripts: bool}>}> */
    private static array $read = [];

    public static function path(Package $package): string
    {
        return $package->directory().'/summary.json';
    }

    /**
     * @return array<string, array{released: ?int, reference: ?string, dev: bool, scripts: bool}>
     */
    public static function versions(Package $package): array
    {
        $path = self::path($package);
        clearstatcache(true, $path);
        $modified = @filemtime($path);

        if ($modified === false) {
            return [];
        }

        if ((self::$read[$path][0] ?? null) !== $modified) {
            $versions = [];

            foreach (json_decode((string) file_get_contents($path), true)['v'] ?? [] as $version => $row) {
                $versions[(string) $version] = ['released' => $row[0], 'reference' => $row[1], 'dev' => (bool) $row[2], 'scripts' => (bool) $row[3]];
            }

            self::$read = [$path => [$modified, $versions]];
        }

        return self::$read[$path][1];
    }

    /**
     * @param  array<string, array{released: ?int, reference: ?string, dev: bool, scripts: bool}>  $versions
     */
    public static function write(Package $package, array $versions): void
    {
        $rows = [];

        foreach ($versions as $version => $info) {
            $rows[(string) $version] = [$info['released'], $info['reference'], (int) $info['dev'], (int) $info['scripts']];
        }

        self::put(self::path($package), (string) json_encode(['v' => (object) $rows], JSON_UNESCAPED_SLASHES));
        unset(self::$read[self::path($package)]);
    }

    /**
     * Replace a file in one step, so that no reader ever sees half of it.
     */
    public static function put(string $path, string $content): void
    {
        @mkdir(dirname($path), 0750, true);
        $temporary = $path.'.'.bin2hex(random_bytes(4));

        file_put_contents($temporary, $content);
        rename($temporary, $path);
    }
}
