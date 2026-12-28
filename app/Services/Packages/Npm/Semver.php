<?php

namespace App\Services\Packages\Npm;

/**
 * As much of semantic versioning as the registry needs: put versions in
 * order, and tell whether one falls in the range of an advisory. Ranges are
 * read the way `npm audit` reads them: pre-releases are ordinary versions.
 */
final class Semver
{
    /** @var array<string, array{0: int, 1: int, 2: int, 3: list<string>}|null> */
    private static array $parsed = [];

    /** @var array<string, list<list<array{0: string, 1: string}>|null>> */
    private static array $ranges = [];

    /**
     * @return array{0: int, 1: int, 2: int, 3: list<string>}|null
     */
    public static function parse(string $version): ?array
    {
        // The same few thousand versions are compared against every advisory of their package.
        if (array_key_exists($version, self::$parsed)) {
            return self::$parsed[$version];
        }

        if (count(self::$parsed) > 50000) {
            self::$parsed = [];
        }

        return self::$parsed[$version] = self::read($version);
    }

    /**
     * @return array{0: int, 1: int, 2: int, 3: list<string>}|null
     */
    private static function read(string $version): ?array
    {
        if (preg_match('/^[v=\s]*(\d+)\.(\d+)\.(\d+)(?:-([0-9A-Za-z.-]+))?(?:\+[0-9A-Za-z.-]+)?$/', trim($version), $m) !== 1) {
            return null;
        }

        return [(int) $m[1], (int) $m[2], (int) $m[3], isset($m[4]) && $m[4] !== '' ? explode('.', $m[4]) : []];
    }

    public static function isStable(string $version): bool
    {
        $parsed = self::parse($version);

        return $parsed !== null && $parsed[3] === [];
    }

    /**
     * Negative, zero or positive, as with any comparison. A version that
     * cannot be read sorts before every version that can.
     */
    public static function compare(string $a, string $b): int
    {
        [$x, $y] = [self::parse($a), self::parse($b)];

        if ($x === null || $y === null) {
            return ($x === null ? 0 : 1) <=> ($y === null ? 0 : 1) ?: strcmp($a, $b);
        }

        for ($i = 0; $i < 3; $i++) {
            if ($x[$i] !== $y[$i]) {
                return $x[$i] <=> $y[$i];
            }
        }

        // A version without a pre-release tag comes after the same version with one.
        if ($x[3] === [] || $y[3] === []) {
            return ($x[3] === [] ? 1 : 0) <=> ($y[3] === [] ? 1 : 0);
        }

        foreach ($x[3] as $i => $part) {
            if (! isset($y[3][$i])) {
                return 1;
            }

            $other = $y[3][$i];
            [$n, $m] = [ctype_digit($part), ctype_digit($other)];

            $order = match (true) {
                $n && $m => (int) $part <=> (int) $other,
                $n => -1,
                $m => 1,
                default => strcmp($part, $other),
            };

            if ($order !== 0) {
                return $order;
            }
        }

        return count($x[3]) <=> count($y[3]);
    }

    /**
     * Whether a version is in a range such as ">=4.0.0 <4.17.21 || 5.0.0".
     * A range written in a way this does not read matches nothing.
     */
    public static function satisfies(string $version, string $range): bool
    {
        if (self::parse($version) === null) {
            return false;
        }

        foreach (self::$ranges[$range] ??= self::sets($range) as $set) {
            if ($set === null) {
                continue;
            }

            foreach ($set as [$operator, $bound]) {
                $order = self::compare($version, $bound);

                $matches = match ($operator) {
                    '<' => $order < 0,
                    '<=' => $order <= 0,
                    '>' => $order > 0,
                    '>=' => $order >= 0,
                    default => $order === 0,
                };

                if (! $matches) {
                    continue 2;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * The alternatives of a range, each a list of comparisons that must all
     * hold. An alternative that cannot be read is null: it matches nothing.
     *
     * @return list<list<array{0: string, 1: string}>|null>
     */
    private static function sets(string $range): array
    {
        if (count(self::$ranges) > 5000) {
            self::$ranges = [];
        }

        $sets = [];

        foreach (explode('||', $range) as $alternative) {
            $comparisons = [];

            foreach (preg_split('/\s+/', trim((string) preg_replace('/([<>=]+)\s+/', '$1', $alternative)), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $comparator) {
                if ($comparator === '*' || $comparator === 'x') {
                    continue;
                }

                if (preg_match('/^(<=|>=|<|>|=)?(.+)$/', $comparator, $m) !== 1 || self::parse($m[2]) === null) {
                    $comparisons = null;

                    break;
                }

                $comparisons[] = [$m[1], $m[2]];
            }

            $sets[] = $comparisons;
        }

        return $sets;
    }
}
