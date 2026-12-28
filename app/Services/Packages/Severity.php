<?php

namespace App\Services\Packages;

/**
 * How bad a finding or an advisory is, and how it compares with a threshold.
 */
final class Severity
{
    public const LEVELS = ['low', 'medium', 'high', 'critical'];

    public const OFF = 'off';

    /**
     * The registries do not agree on the words: npm says "moderate".
     */
    public static function normalize(?string $severity): string
    {
        $severity = strtolower(trim((string) $severity));

        return match (true) {
            $severity === 'moderate' => 'medium',
            in_array($severity, self::LEVELS, true) => $severity,
            // An advisory nobody rated is not treated as harmless.
            default => 'medium',
        };
    }

    public static function rank(?string $severity): int
    {
        $rank = array_search($severity, self::LEVELS, true);

        return $rank === false ? -1 : $rank;
    }

    public static function reaches(?string $severity, string $threshold): bool
    {
        return $threshold !== self::OFF && self::rank($threshold) >= 0 && self::rank($severity) >= self::rank($threshold);
    }

    public static function worst(?string $a, ?string $b): ?string
    {
        return self::rank($a) >= self::rank($b) ? $a : $b;
    }
}
