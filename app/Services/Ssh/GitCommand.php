<?php

namespace App\Services\Ssh;

/**
 * What a Git client asks for over SSH: one of three programs and a
 * repository, as in  git-upload-pack 'acme-shop/shop-api.git'
 */
final class GitCommand
{
    private const PATTERN = '~^git[ -](upload-pack|receive-pack|upload-archive) \'?/?([a-z0-9][a-z0-9._-]*)/([a-z0-9][a-z0-9._-]*?)(?:\.git)?/?\'?$~';

    private function __construct(
        /** upload-pack (clone and fetch), receive-pack (push) or upload-archive */
        public readonly string $program,
        public readonly string $project,
        public readonly string $repository,
    ) {}

    /** Null for anything else: there is no shell here. */
    public static function parse(string $command): ?self
    {
        return preg_match(self::PATTERN, trim($command), $m) === 1 ? new self($m[1], $m[2], $m[3]) : null;
    }

    public function writes(): bool
    {
        return $this->program === 'receive-pack';
    }
}
