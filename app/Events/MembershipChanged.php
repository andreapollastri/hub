<?php

namespace App\Events;

use App\Enums\ProjectRole;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Somebody came into a project ($before is null), has another role in it, or
 * left it ($now is null).
 */
final class MembershipChanged
{
    use Dispatchable;

    public function __construct(
        public readonly Project $project,
        public readonly User $person,
        public readonly ?ProjectRole $before,
        public readonly ?ProjectRole $now,
        public readonly ?User $by,
    ) {}
}
