<?php

namespace App\Events;

use App\Models\Repository;
use App\Models\SecurityFinding;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The default branch has problems of security it did not have before, high
 * or worse.
 */
final class FindingsOpened
{
    use Dispatchable;

    /**
     * @param  list<SecurityFinding>  $findings  worst first
     * @param  bool  $first  it was the first look at this repository
     */
    public function __construct(public readonly Repository $repository, public readonly array $findings, public readonly bool $first) {}
}
