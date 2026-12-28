<?php

namespace App\Services\Packages\Composer;

/**
 * The "composer/2.0" compact form of a list of versions: the first one is
 * whole, each of the following holds only what differs from the one before,
 * and "__unset" stands for a key that is gone.
 */
final class Metadata
{
    private const UNSET = '__unset';

    /**
     * @param  list<array<string, mixed>>  $versions
     * @return list<array<string, mixed>>
     */
    public static function expand(array $versions): array
    {
        $expanded = [];
        $current = null;

        foreach ($versions as $version) {
            if (! is_array($version)) {
                continue;
            }

            if ($current === null) {
                $expanded[] = $current = $version;

                continue;
            }

            foreach ($version as $key => $value) {
                if ($value === self::UNSET) {
                    unset($current[$key]);
                } else {
                    $current[$key] = $value;
                }
            }

            $expanded[] = $current;
        }

        return $expanded;
    }

    /**
     * @param  list<array<string, mixed>>  $versions
     * @return list<array<string, mixed>>
     */
    public static function minify(array $versions): array
    {
        $minified = [];
        $previous = null;

        foreach ($versions as $version) {
            if ($previous === null) {
                $minified[] = $previous = $version;

                continue;
            }

            $difference = [];

            foreach ($version as $key => $value) {
                if (! array_key_exists($key, $previous) || $previous[$key] !== $value) {
                    $difference[$key] = $value;
                }
            }

            foreach ($previous as $key => $value) {
                if (! array_key_exists($key, $version)) {
                    $difference[$key] = self::UNSET;
                }
            }

            $minified[] = $difference;
            $previous = $version;
        }

        return $minified;
    }
}
