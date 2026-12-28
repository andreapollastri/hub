<?php

namespace App\Events;

use App\Models\PullRequest;
use App\Models\User;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Something happened to a pull request. $what is the type of its line in the
 * conversation (opened, pushed, merged…), or "reviewed" or "commented".
 */
final class PullRequestChanged
{
    use Dispatchable;

    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public readonly PullRequest $pull,
        public readonly string $what,
        public readonly ?User $by,
        public readonly array $details = [],
    ) {}
}
