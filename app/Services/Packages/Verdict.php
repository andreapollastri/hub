<?php

namespace App\Services\Packages;

/**
 * What the rules say about one version: served, waiting, or refused.
 */
final readonly class Verdict
{
    public const ALLOWED = 'allowed';

    public const HELD = 'held';

    public const BLOCKED = 'blocked';

    public function __construct(public string $status, public string $code = 'ok', public string $reason = '') {}

    public static function allowed(string $code = 'ok', string $reason = ''): self
    {
        return new self(self::ALLOWED, $code, $reason);
    }

    public static function held(string $code, string $reason): self
    {
        return new self(self::HELD, $code, $reason);
    }

    public static function blocked(string $code, string $reason): self
    {
        return new self(self::BLOCKED, $code, $reason);
    }

    public function isAllowed(): bool
    {
        return $this->status === self::ALLOWED;
    }
}
