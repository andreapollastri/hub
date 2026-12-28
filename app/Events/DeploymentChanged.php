<?php

namespace App\Events;

use App\Models\Deployment;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A release waits for somebody, went to the server, or is over.
 */
final class DeploymentChanged
{
    use Dispatchable;

    /**
     * @param  'waiting'|'started'|'finished'  $what
     */
    public function __construct(public readonly Deployment $deployment, public readonly string $what) {}
}
