<?php

namespace App\Events;

use App\Models\GitMirror;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The copy of a repository on GitHub does not follow any more, and does not
 * start again by itself.
 */
final class MirrorStopped
{
    use Dispatchable;

    public function __construct(public readonly GitMirror $mirror) {}
}
