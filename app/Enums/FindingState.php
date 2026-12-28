<?php

namespace App\Enums;

enum FindingState: string
{
    case Open = 'open';
    /** Somebody looked at it and decided it does not count. */
    case Dismissed = 'dismissed';
    /** The default branch does not have it any more. */
    case Fixed = 'fixed';
}
